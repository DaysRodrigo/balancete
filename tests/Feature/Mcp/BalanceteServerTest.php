<?php

use App\Mcp\BalanceteServer;
use App\Mcp\ToolAdapter;
use App\Models\Bill;
use App\Tools\ListTransactions;
use App\Tools\OpenBills;
use App\Tools\SumByCategory;
use App\Tools\TopCounterparties;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Server\Registrar;

const APP_TOOLS = [SumByCategory::class, ListTransactions::class, TopCounterparties::class, OpenBills::class];

/** Calls one MCP tool and returns [isError, decoded JSON of its text content]. */
function callMcpTool(string $appTool, array $arguments): array
{
    $response = BalanceteServer::tool(new ToolAdapter(app($appTool)), $arguments);
    $result = (fn () => $this->response->toArray())->call($response)['result'];

    expect($result['content'])->toHaveCount(1)
        ->and($result['content'][0]['type'])->toBe('text');

    return [$result['isError'], json_decode($result['content'][0]['text'], true)];
}

/** @return list<array<string, mixed>> */
function mcpToolList(): array
{
    return (fn () => $this->items)->call(BalanceteServer::tools());
}

it('registers only the local stdio server "balancete", with no HTTP route', function () {
    $registrar = app(Registrar::class);

    expect($registrar->getLocalServer('balancete'))->toBeCallable()
        ->and(array_keys($registrar->servers()))->toBe(['balancete']);
});

it('lists exactly the 4 app tools, with their names, descriptions and schemas', function () {
    $tools = collect(mcpToolList())->keyBy('name');

    expect($tools->keys()->sort()->values()->all())->toBe(['list_transactions', 'open_bills', 'sum_by_category', 'top_counterparties']);

    foreach (APP_TOOLS as $class) {
        $appTool = app($class);
        $schema = $appTool->parameters();
        if (isset($schema['properties']['limit']['maximum'])) {
            $schema['properties']['limit']['maximum'] = 20;
        }

        expect($tools[$appTool->name()]['description'])->toBe($appTool->description())
            ->and($tools[$appTool->name()]['inputSchema'])->toEqual($schema);
    }
});

it('marks every tool read-only, idempotent and not destructive', function () {
    foreach (mcpToolList() as $tool) {
        expect($tool['annotations'])->toMatchArray([
            'readOnlyHint' => true,
            'idempotentHint' => true,
            'destructiveHint' => false,
        ]);
    }
});

it('caps the limit offered in the schema at 20', function () {
    $list = collect(mcpToolList())->firstWhere('name', 'list_transactions');

    expect($list['inputSchema']['properties']['limit']['maximum'])->toBe(20);
});

it('offers tools only: no resources or prompts', function () {
    expect((fn () => $this->items)->call(BalanceteServer::resources()))->toBe([])
        ->and((fn () => $this->items)->call(BalanceteServer::prompts()))->toBe([]);
});

it('returns the same data as the app tool on real data', function () {
    importHistoryDataset();
    $args = ['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte'];

    [$isError, $result] = callMcpTool(SumByCategory::class, $args);

    expect($isError)->toBeFalse()
        ->and($result)->toBe((new SumByCategory)->handle($args))
        ->and($result['formatted'])->toStartWith('R$');
});

it('returns the same rows as the app tool for every list tool', function () {
    importHistoryDataset();
    Bill::create(['counterparty' => 'FORNECEDOR ABC', 'amount_cents' => 12345, 'due_on' => '2026-12-01']);
    $period = ['from' => '2026-07-01', 'to' => '2026-12-31', 'direction' => 'out'];

    foreach ([[ListTransactions::class, ['limit' => 5]], [TopCounterparties::class, $period], [OpenBills::class, []]] as [$class, $args]) {
        [$isError, $result] = callMcpTool($class, $args);

        expect($isError)->toBeFalse()
            ->and($result)->toBe(app($class)->handle($args));
    }
});

it('answers invalid arguments with an error result carrying the valid options', function () {
    (new CategorySeeder)->run();

    [$isError, $result] = callMcpTool(SumByCategory::class, ['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Inexistente']);

    expect($isError)->toBeTrue()
        ->and($result['error'])->toBeString()
        ->and($result['details'])->toHaveKey('category')
        ->and($result['valid_options'])->toContain('Transporte');
});

it('answers an unknown parameter with an error result', function () {
    [$isError, $result] = callMcpTool(OpenBills::class, ['sql' => 'drop table bills']);

    expect($isError)->toBeTrue()
        ->and($result['valid_options'])->toBe(array_keys((new OpenBills)->parameters()['properties']));
});

it('answers a crash with a generic error, logging only the exception class', function () {
    $crashing = new class extends SumByCategory
    {
        public function handle(array $args): array
        {
            throw new RuntimeException('SQLSTATE secret detail');
        }
    };
    app()->instance(SumByCategory::class, $crashing);
    Log::spy();

    [$isError, $result] = callMcpTool(SumByCategory::class, ['from' => '2026-07-01', 'to' => '2026-12-31']);

    expect($isError)->toBeTrue()
        ->and($result)->toBe(['error' => ToolAdapter::FAILED])
        ->and(json_encode($result))->not->toContain('secret');
    Log::shouldHaveReceived('warning')->once()
        ->with('MCP tool failed.', ['tool' => 'sum_by_category', 'exception' => 'RuntimeException']);
});

it('caps a limit above 20 and lists at most 20 rows', function () {
    importHistoryDataset();

    [$isError, $result] = callMcpTool(ListTransactions::class, ['limit' => 50]);

    expect($isError)->toBeFalse()
        ->and($result['transactions'])->toHaveCount(20)
        ->and($result)->toBe((new ListTransactions)->handle(['limit' => 20]));
});

it('lists at most 20 open bills, with count and total over all of them', function () {
    foreach (range(1, 25) as $n) {
        Bill::create(['counterparty' => "FORNECEDOR $n", 'amount_cents' => 100, 'due_on' => '2026-12-01']);
    }

    [, $result] = callMcpTool(OpenBills::class, []);

    expect($result['bills'])->toHaveCount(20)
        ->and($result['count'])->toBe(25)
        ->and($result['formatted'])->toBe('R$ 25,00');
});

it('still validates a limit that is not a number', function () {
    [$isError, $result] = callMcpTool(ListTransactions::class, ['limit' => 'all']);

    expect($isError)->toBeTrue()
        ->and($result['details'])->toHaveKey('limit');
});
