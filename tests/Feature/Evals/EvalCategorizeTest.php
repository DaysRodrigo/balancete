<?php

use App\Ai\Categorization;
use App\Ai\Categorizer;
use App\Ai\InvalidAiResponse;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Import;
use App\Models\LlmCall;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\ValueObjects\Usage;
use Tests\Fakes\FakeEmbedder;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    fakeEmbedder();
    $this->travelTo('2026-12-03 10:00:00');
    $this->results = sys_get_temp_dir().'/eval-results-'.bin2hex(random_bytes(6));
});

/** A dataset directory with history.csv and test.csv; $test rows are [description, value, category]. */
function evalDataset(array $history, array $test): string
{
    $dir = sys_get_temp_dir().'/eval-dataset-'.bin2hex(random_bytes(6));
    mkdir($dir);
    foreach (['history' => $history, 'test' => $test] as $name => $rows) {
        $lines = array_map(fn (array $row) => "01/07/2026;{$row[0]};{$row[1]};{$row[2]}", $rows);
        file_put_contents("$dir/$name.csv", STATEMENT_HEADER.implode("\n", $lines)."\n");
    }

    return $dir;
}

function energyHistory(): array
{
    return [
        ['PAG BOLETO ENEL', '-310,00', 'Energia'],
        ['PAG BOLETO CPFL', '-290,00', 'Energia'],
        ['PAG BOLETO LIGHT', '-305,50', 'Energia'],
    ];
}

/** Runs eval:categorize and returns the runs stored in today's results file. */
function runEval(string $dataset, string $results, array $options = []): array
{
    test()->artisan('eval:categorize', ['--dataset' => $dataset, '--results' => $results, ...$options])->assertSuccessful();

    return json_decode(file_get_contents("$results/2026-12-03.json"), true);
}

function controlledCase(): string
{
    fakeCategorizer([
        new Categorization('Energia', 0.9, 'r'),   // line 2: Energia, right, auto-accepted
        new Categorization('Energia', 0.95, 'r'),  // line 3: Telecom -> Energia, auto-accepted
        new Categorization('Telecom', 0.9, 'r'),   // line 4: right, but no example agrees: review
        new InvalidAiResponse('x'),                // line 5: Aluguel, fails twice: uncategorized
        new InvalidAiResponse('x'),
        new Categorization('Energia', 0.8, 'r'),   // line 6: Telecom -> Energia, auto-accepted
    ]);

    return evalDataset(energyHistory(), [
        ['PAG BOLETO ENEL SP', '-320,00', 'Energia'],
        ['VIVO FIBRA', '-120,00', 'Telecom'],
        ['CLARO MOVEL', '-80,00', 'Telecom'],
        ['ALUGUEL SALA 12', '-2.500,00', 'Aluguel'],
        ['TIM PLANO EMPRESA', '-99,90', 'Telecom'],
    ]);
}

it('measures overall and per-category accuracy, confusions and the review queue', function () {
    config(['balancete.review_threshold' => 0.7]);

    $run = runEval(controlledCase(), $this->results)[0];

    expect($run)->toMatchArray([
        'ran_at' => now()->toIso8601String(),
        'fewshot' => true,
        'history_count' => 3,
        'test_count' => 5,
        'correct' => 2,
        'accuracy' => 0.4,
        'review_threshold' => 0.7,
    ])
        ->and($run['per_category'])->toBe([
            ['category' => 'Aluguel', 'count' => 1, 'correct' => 0, 'accuracy' => 0],
            ['category' => 'Energia', 'count' => 1, 'correct' => 1, 'accuracy' => 1],
            ['category' => 'Telecom', 'count' => 3, 'correct' => 1, 'accuracy' => 0.3333],
        ])
        ->and($run['top_confusions'])->toBe([
            ['expected' => 'Telecom', 'got' => 'Energia', 'count' => 2],
            ['expected' => 'Aluguel', 'got' => 'Sem categoria', 'count' => 1],
        ])
        ->and($run['review'])->toBe([
            'count' => 2, 'correct' => 1, 'accuracy' => 0.5,
            'auto_count' => 3, 'auto_correct' => 1, 'auto_accuracy' => 0.3333,
        ])
        ->and($run['errors'])->toBe([
            ['row' => 3, 'expected' => 'Telecom', 'got' => 'Energia', 'confidence' => 0.95],
            ['row' => 5, 'expected' => 'Aluguel', 'got' => 'Sem categoria', 'confidence' => null],
            ['row' => 6, 'expected' => 'Telecom', 'got' => 'Energia', 'confidence' => 0.8],
        ]);
});

it('prints the metrics as a readable table', function () {
    $this->artisan('eval:categorize', ['--dataset' => controlledCase(), '--results' => $this->results])
        ->expectsOutputToContain('40.0% (2/5)')
        ->expectsOutputToContain('Telecom → Energia')
        ->expectsOutputToContain('Review queue')
        ->assertSuccessful();
});

it('keeps only the 5 most common confusions, most frequent first, ties by name', function () {
    $pairs = [
        ['Telecom', 'Energia'], ['Telecom', 'Energia'], ['Telecom', 'Energia'],
        ['Aluguel', 'Energia'], ['Aluguel', 'Energia'],
        ['Transporte', 'Energia'], ['Impostos', 'Energia'], ['Fornecedores', 'Energia'], ['Alimentação', 'Energia'],
    ];
    fakeCategorizer(array_map(fn (array $pair) => new Categorization($pair[1], 0.9, 'r'), $pairs));
    $dataset = evalDataset(energyHistory(), array_map(fn (array $pair, int $i) => ["COMPRA $i", '-10,00', $pair[0]], $pairs, array_keys($pairs)));

    $run = runEval($dataset, $this->results, ['--fewshot' => 'off'])[0];

    expect($run['top_confusions'])->toBe([
        ['expected' => 'Telecom', 'got' => 'Energia', 'count' => 3],
        ['expected' => 'Aluguel', 'got' => 'Energia', 'count' => 2],
        ['expected' => 'Alimentação', 'got' => 'Energia', 'count' => 1],
        ['expected' => 'Fornecedores', 'got' => 'Energia', 'count' => 1],
        ['expected' => 'Impostos', 'got' => 'Energia', 'count' => 1],
    ]);
});

it('passes the nearest history rows as examples with few-shot on', function () {
    $categorizer = fakeCategorizer([new Categorization('Energia', 0.9, 'r')]);

    runEval(evalDataset(energyHistory(), [['PAG BOLETO ENEL SP', '-320,00', 'Energia']]), $this->results);

    expect($categorizer->calls[0]['examples'])->toHaveCount(3)
        ->and(array_column($categorizer->calls[0]['examples'], 'category'))->each->toBe('Energia');
});

it('passes no examples with few-shot off', function () {
    $categorizer = fakeCategorizer([new Categorization('Energia', 0.9, 'r')]);

    $run = runEval(evalDataset(energyHistory(), [['PAG BOLETO ENEL SP', '-320,00', 'Energia']]), $this->results, ['--fewshot' => 'off']);

    expect($categorizer->calls[0]['examples'])->toBe([])
        ->and($run[0]['fewshot'])->toBeFalse();
});

it('measures only layer 2: an exact rule is never applied', function () {
    $categorizer = fakeCategorizer([new Categorization('Telecom', 0.9, 'r')]);
    CategoryRule::create(['pattern' => 'enel', 'category_id' => Category::where('name', 'Energia')->value('id')]);

    $run = runEval(evalDataset(energyHistory(), [['PAG BOLETO ENEL SP', '-320,00', 'Energia']]), $this->results);

    expect($categorizer->calls)->toHaveCount(1)
        ->and($run[0]['correct'])->toBe(0);
});

it('hides the labeled transactions already in the database from the neighbor search', function () {
    $import = Import::create(['file_name' => 'x.csv', 'file_hash' => str_repeat('b', 64), 'account' => 'Banco Falso 0001', 'status' => 'done']);
    $outside = Transaction::create([
        'import_id' => $import->id, 'occurred_on' => '2026-07-01', 'description_raw' => 'PAG BOLETO ENEL SP',
        'description_normalized' => 'pag boleto enel sp', 'amount_cents' => 100, 'direction' => 'out',
        'fingerprint' => str_repeat('c', 64), 'embedding' => (new FakeEmbedder)->embed('PAG BOLETO ENEL SP'),
    ]);
    $outside->labelByUser(Category::where('name', 'Aluguel')->value('id'), 'user');
    $categorizer = fakeCategorizer([new Categorization('Energia', 0.9, 'r')]);

    runEval(evalDataset(energyHistory(), [['PAG BOLETO ENEL SP', '-320,00', 'Energia']]), $this->results);

    expect(array_column($categorizer->calls[0]['examples'], 'category'))->not->toContain('Aluguel')
        ->and($outside->fresh()->category_source)->toBe('user');
});

it('counts a categorization that throws as uncategorized and moves on', function () {
    fakeCategorizer([new RuntimeException('timeout'), new Categorization('Telecom', 0.9, 'r')]);

    $run = runEval(evalDataset(energyHistory(), [
        ['PAG BOLETO ENEL SP', '-320,00', 'Energia'],
        ['VIVO FIBRA', '-120,00', 'Telecom'],
    ]), $this->results, ['--fewshot' => 'off']);

    expect($run[0]['correct'])->toBe(1)
        ->and($run[0]['errors'])->toBe([['row' => 2, 'expected' => 'Energia', 'got' => 'Sem categoria', 'confidence' => null]]);
});

it('reads tokens and latency from the llm_calls of the run, with the chosen model', function () {
    app()->forgetInstance(Categorizer::class);
    $fake = Prism::fake([
        StructuredResponseFake::make()->withStructured(['category' => 'Energia', 'confidence' => 0.9, 'reason' => 'r'])->withUsage(new Usage(300, 20)),
        StructuredResponseFake::make()->withStructured(['category' => 'Telecom', 'confidence' => 0.9, 'reason' => 'r'])->withUsage(new Usage(200, 10)),
    ]);

    $run = runEval(evalDataset(energyHistory(), [
        ['PAG BOLETO ENEL SP', '-320,00', 'Energia'],
        ['VIVO FIBRA', '-120,00', 'Telecom'],
    ]), $this->results, ['--model' => 'llama3.2:3b'])[0];

    $fake->assertRequest(fn (array $requests) => expect($requests[0]->model())->toBe('llama3.2:3b'));
    expect($run['model'])->toBe('llama3.2:3b')
        ->and($run['llm'])->toMatchArray([
            'calls' => 2,
            'failed_calls' => 0,
            'prompt_tokens' => 500,
            'completion_tokens' => 30,
            'total_tokens' => 530,
            'mean_tokens_per_transaction' => 265,
        ])
        ->and($run['llm']['mean_latency_ms_per_transaction'])->toBeInt();
});

it('defaults to the configured chat model', function () {
    config(['services.ollama.chat_model' => 'qwen2.5:3b']);
    fakeCategorizer([new Categorization('Energia', 0.9, 'r')]);

    $run = runEval(evalDataset(energyHistory(), [['PAG BOLETO ENEL SP', '-320,00', 'Energia']]), $this->results);

    expect($run[0]['model'])->toBe('qwen2.5:3b');
});

it('rolls back everything it wrote, llm_calls included', function () {
    app()->forgetInstance(Categorizer::class);
    Prism::fake([StructuredResponseFake::make()->withStructured(['category' => 'Energia', 'confidence' => 0.9, 'reason' => 'r'])]);
    $before = [Transaction::count(), Import::count(), LlmCall::count()];

    runEval(evalDataset(energyHistory(), [['PAG BOLETO ENEL SP', '-320,00', 'Energia']]), $this->results);

    expect([Transaction::count(), Import::count(), LlmCall::count()])->toBe($before);
});

it('rolls back and fails when the run breaks midway', function () {
    fakeCategorizer([new Categorization('Energia', 0.9, 'r')]);
    $before = [Transaction::count(), Import::count()];
    $dataset = evalDataset(energyHistory(), [['PAG BOLETO ENEL SP', '-320,00', 'Categoria Inexistente']]);

    $this->artisan('eval:categorize', ['--dataset' => $dataset, '--results' => $this->results])->assertFailed();

    expect([Transaction::count(), Import::count()])->toBe($before)
        ->and(is_file("{$this->results}/2026-12-03.json"))->toBeFalse();
});

it('appends each run of the day to the same file', function () {
    fakeCategorizer([new Categorization('Energia', 0.9, 'r'), new Categorization('Energia', 0.9, 'r')]);
    $dataset = evalDataset(energyHistory(), [['PAG BOLETO ENEL SP', '-320,00', 'Energia']]);

    runEval($dataset, $this->results, ['--fewshot' => 'off']);
    $runs = runEval($dataset, $this->results);

    expect($runs)->toHaveCount(2)
        ->and(array_column($runs, 'fewshot'))->toBe([false, true]);
});

it('never writes a description to the results file', function () {
    runEval(controlledCase(), $this->results);

    $json = file_get_contents("{$this->results}/2026-12-03.json");
    foreach (['ENEL', 'VIVO', 'CLARO', 'ALUGUEL SALA', 'TIM PLANO', 'CPFL', 'LIGHT'] as $text) {
        expect($json)->not->toContain($text);
    }
    expect($json)->toContain('"expected": "Telecom"')
        ->and($json)->toStartWith("[\n    {");
});

it('writes accents unescaped', function () {
    fakeCategorizer([new Categorization('Energia', 0.9, 'r')]);

    runEval(evalDataset(energyHistory(), [['PAG TARIFA', '-10,00', 'Tarifas bancárias']]), $this->results);

    expect(file_get_contents("{$this->results}/2026-12-03.json"))->toContain('Tarifas bancárias');
});

it('rejects invalid options', function (array $options) {
    $this->artisan('eval:categorize', ['--results' => $this->results, ...$options])->assertFailed();

    expect(is_dir($this->results))->toBeFalse();
})->with([
    'fewshot not on/off' => [['--fewshot' => 'maybe']],
    'empty model' => [['--model' => ' ']],
    'missing dataset' => [['--dataset' => '/nonexistent/dataset']],
]);
