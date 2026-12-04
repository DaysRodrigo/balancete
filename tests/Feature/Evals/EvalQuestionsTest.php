<?php

use App\Ai\Embedder;
use App\Models\Bill;
use App\Models\Category;
use App\Models\Import;
use App\Models\LlmCall;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Usage;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    fakeEmbedder();
    $this->travelTo('2026-12-04 10:00:00');
    $this->results = sys_get_temp_dir().'/eval-results-'.bin2hex(random_bytes(6));
    $this->dataset = questionsDataset();
});

/**
 * A small labeled dataset: Alimentação in September 2026 is R$ 30,50 (history 10,00 +
 * 20,50) and the only sale is R$ 100,00 (test.csv: both files are loaded labeled).
 * Open bills due by 2026-12-31: only ENEL SP, R$ 387,90.
 */
function questionsDataset(): string
{
    $dir = sys_get_temp_dir().'/eval-dataset-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents("$dir/history.csv", STATEMENT_HEADER
        ."01/09/2026;PADARIA ALVES;-10,00;Alimentação\n"
        ."02/09/2026;RESTAURANTE VIEIRA SUSHI;-20,50;Alimentação\n");
    file_put_contents("$dir/test.csv", STATEMENT_HEADER
        ."03/09/2026;CIELO VENDAS CREDITO;100,00;Vendas\n");
    file_put_contents("$dir/bills.csv", "counterparty;amount_cents;due_on;direction;status\n"
        ."ENEL SP;38790;2026-12-28;out;open\n"
        ."CLIENTE ALFA;250000;2027-01-10;in;open\n"
        ."CONTABILIDADE EXEMPLO;90000;2026-12-15;out;paid\n");

    return $dir;
}

function question(string $id, string $tool, int $cents, array $arguments = []): array
{
    return [
        'id' => $id,
        'question' => "Pergunta secreta $id?",
        'expected_tool' => $tool,
        'expected_cents' => $cents,
        'reference_arguments' => $arguments,
    ];
}

function questionsFile(array $questions): string
{
    $file = sys_get_temp_dir().'/questions-'.bin2hex(random_bytes(6)).'.json';
    file_put_contents($file, json_encode($questions));

    return $file;
}

const FOOD_SEPTEMBER = ['from' => '2026-09-01', 'to' => '2026-09-30', 'category' => 'Alimentação'];

/** Runs eval:questions and returns the runs stored in today's results file. */
function runQuestions(array $questions, array $options = []): array
{
    test()->artisan('eval:questions', [
        '--dataset' => test()->dataset,
        '--results' => test()->results,
        '--questions' => questionsFile($questions),
        ...$options,
    ])->assertSuccessful();

    return json_decode(file_get_contents(test()->results.'/2026-12-04.json'), true);
}

it('scores the tool and the value of each answer', function () {
    fakeOllamaChat([
        // q1: right tool, right amount, taken from the tool.
        ollamaToolCall('sum_by_category', FOOD_SEPTEMBER),
        ollamaText('Você gastou R$ 30,50 com alimentação.'),
        // q2: no tool; the right amount, but from nowhere.
        ollamaText('Foram R$ 30,50.'),
        // q3: right tool, wrong amount.
        ollamaToolCall('sum_by_category', ['from' => '2026-09-01', 'to' => '2026-09-30']),
        ollamaText('Entraram R$ 100,00 e saíram R$ 30,50.'),
    ]);

    $run = runQuestions([
        question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER),
        question('q2', 'sum_by_category', 3050, FOOD_SEPTEMBER),
        question('q3', 'sum_by_category', 9999),
    ])[0];

    expect($run)->toMatchArray([
        'eval' => 'questions',
        'ran_at' => '2026-12-04T10:00:00-03:00',
        'question_count' => 3,
        'tool_correct' => 2,
        'tool_accuracy' => 0.6667,
        'value_correct' => 1,
        'value_accuracy' => 0.3333,
        'both_correct' => 1,
        'both_accuracy' => 0.3333,
    ]);

    $questions = array_map(fn (array $q) => array_diff_key($q, ['latency_ms' => true]), $run['questions']);
    expect($questions)->toBe([
        ['id' => 'q1', 'tools' => ['sum_by_category'], 'tool_ok' => true, 'value_ok' => true, 'amounts_cents' => [3050]],
        ['id' => 'q2', 'tools' => [], 'tool_ok' => false, 'value_ok' => false, 'amounts_cents' => [3050]],
        ['id' => 'q3', 'tools' => ['sum_by_category'], 'tool_ok' => true, 'value_ok' => false, 'amounts_cents' => [10000, 3050]],
    ])
        ->and($run['questions'][0]['latency_ms'])->toBeInt();
});

it('does not count a call the tool answered with an error as the right tool', function () {
    fakeOllamaChat([
        ollamaToolCall('sum_by_category', ['from' => '2026-09-30', 'to' => '2026-09-01']),
        ollamaText('Não consegui.'),
    ]);

    $run = runQuestions([question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER)])[0];

    expect($run['questions'][0])->toMatchArray(['tools' => ['sum_by_category'], 'tool_ok' => false, 'value_ok' => false]);
});

it('counts a question that throws as wrong, keeps only the exception class and moves on', function () {
    Http::fake(['*/api/chat' => Http::sequence()
        ->push(['error' => 'down'], 500)
        ->push(ollamaToolCall('sum_by_category', FOOD_SEPTEMBER))
        ->push(ollamaText('R$ 30,50.')),
    ]);

    $run = runQuestions([
        question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER),
        question('q2', 'sum_by_category', 3050, FOOD_SEPTEMBER),
    ])[0];

    expect($run['questions'][0])->toBe(['id' => 'q1', 'tool_ok' => false, 'value_ok' => false, 'error' => 'PrismException'])
        ->and($run['questions'][1])->toMatchArray(['tool_ok' => true, 'value_ok' => true])
        ->and($run['both_correct'])->toBe(1);
});

it('lets the tools see only the dataset during the run', function () {
    $import = Import::create(['file_name' => 'x.csv', 'file_hash' => str_repeat('b', 64), 'account' => 'Banco Falso 0001', 'status' => 'done']);
    $outside = Transaction::create([
        'import_id' => $import->id, 'occurred_on' => '2026-09-15', 'description_raw' => 'PADARIA FORA',
        'description_normalized' => 'padaria fora', 'amount_cents' => 777, 'direction' => 'out',
        'fingerprint' => str_repeat('c', 64),
        'category_id' => Category::where('name', 'Alimentação')->value('id'), 'category_source' => 'user',
    ]);
    fakeOllamaChat([ollamaToolCall('sum_by_category', FOOD_SEPTEMBER), ollamaText('R$ 30,50.')]);

    $run = runQuestions([question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER)])[0];

    expect($run['questions'][0]['value_ok'])->toBeTrue()
        ->and($outside->fresh())->not->toBeNull();
});

it('freezes today at 2026-12-31 for the questions only', function () {
    $fake = Prism::fake([TextResponseFake::make()->withText('ok')]);

    $run = runQuestions([question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER)])[0];

    $fake->assertRequest(fn (array $requests) => expect($requests[0]->systemPrompts()[0]->content)->toContain('Today is 2026-12-31'));
    expect($run['ran_at'])->toBe('2026-12-04T10:00:00-03:00')
        ->and(now()->toDateTimeString())->toBe('2026-12-04 10:00:00');
});

it('never calls the embedder', function () {
    $this->mock(Embedder::class)->shouldNotReceive('embed');
    Prism::fake([TextResponseFake::make()->withText('ok')]);

    runQuestions([question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER)]);
});

it('reads tokens and latency from the chat llm_calls of the run, with the chosen model', function () {
    $fake = Prism::fake([
        TextResponseFake::make()->withText('ok')->withUsage(new Usage(300, 20)),
        TextResponseFake::make()->withText('ok')->withUsage(new Usage(200, 10)),
    ]);

    $run = runQuestions([
        question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER),
        question('q2', 'sum_by_category', 3050, FOOD_SEPTEMBER),
    ], ['--model' => 'llama3.2:3b'])[0];

    $fake->assertRequest(fn (array $requests) => expect($requests[0]->model())->toBe('llama3.2:3b'));
    expect($run['model'])->toBe('llama3.2:3b')
        ->and($run['llm'])->toMatchArray([
            'calls' => 2,
            'failed_calls' => 0,
            'prompt_tokens' => 500,
            'completion_tokens' => 30,
            'total_tokens' => 530,
            'mean_tokens_per_question' => 265,
        ])
        ->and($run['llm']['mean_latency_ms_per_question'])->toBeInt();
});

it('defaults to the configured chat model', function () {
    config(['services.ollama.chat_model' => 'qwen2.5:3b']);
    Prism::fake([TextResponseFake::make()->withText('ok')]);

    $run = runQuestions([question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER)]);

    expect($run[0]['model'])->toBe('qwen2.5:3b');
});

it('rolls back everything it wrote, llm_calls included', function () {
    $before = [Transaction::count(), Import::count(), LlmCall::count()];
    fakeOllamaChat([ollamaToolCall('sum_by_category', FOOD_SEPTEMBER), ollamaText('R$ 30,50.')]);

    runQuestions([question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER)]);

    expect([Transaction::count(), Import::count(), LlmCall::count()])->toBe($before);
});

it('rolls back and fails when the dataset breaks the run', function () {
    file_put_contents("{$this->dataset}/test.csv", STATEMENT_HEADER."03/09/2026;VENDA;100,00;Categoria Inexistente\n");
    $before = [Transaction::count(), Import::count()];

    $this->artisan('eval:questions', [
        '--dataset' => $this->dataset, '--results' => $this->results,
        '--questions' => questionsFile([question('q1', 'sum_by_category', 3050)]),
    ])->assertFailed();

    expect([Transaction::count(), Import::count()])->toBe($before)
        ->and(is_file("{$this->results}/2026-12-04.json"))->toBeFalse();
});

it('appends each run of the day to the same file, without question or answer text', function () {
    Prism::fake([
        TextResponseFake::make()->withText('Resposta confidencial R$ 1,00.'),
        TextResponseFake::make()->withText('Resposta confidencial R$ 1,00.'),
    ]);

    runQuestions([question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER)]);
    $runs = runQuestions([question('q1', 'sum_by_category', 3050, FOOD_SEPTEMBER)]);

    $json = file_get_contents("{$this->results}/2026-12-04.json");
    expect($runs)->toHaveCount(2)
        ->and(array_column($runs, 'eval'))->toBe(['questions', 'questions'])
        ->and($json)->not->toContain('confidencial')
        ->and($json)->not->toContain('secreta')
        ->and($json)->not->toContain('PADARIA')
        ->and($json)->toStartWith("[\n    {");
});

it('rejects invalid options and question files', function (array $options) {
    $this->artisan('eval:questions', ['--results' => $this->results, '--dataset' => $this->dataset, ...$options])->assertFailed();

    expect(is_dir($this->results))->toBeFalse();
})->with([
    'empty model' => fn () => ['--model' => ' '],
    'missing dataset' => fn () => ['--dataset' => '/nonexistent/dataset'],
    'missing questions file' => fn () => ['--questions' => '/nonexistent/questions.json'],
    'invalid json' => fn () => ['--questions' => tempCsv('{not json', 'q.json')],
    'empty list' => fn () => ['--questions' => questionsFile([])],
    'unknown tool' => fn () => ['--questions' => questionsFile([question('q1', 'pay_bills', 100)])],
    'cents as float' => fn () => ['--questions' => questionsFile([[...question('q1', 'sum_by_category', 1), 'expected_cents' => 30.5]])],
    'negative cents' => fn () => ['--questions' => questionsFile([question('q1', 'sum_by_category', -100)])],
    'blank question' => fn () => ['--questions' => questionsFile([[...question('q1', 'sum_by_category', 1), 'question' => ' ']])],
    'duplicate id' => fn () => ['--questions' => questionsFile([question('q1', 'sum_by_category', 1), question('q1', 'sum_by_category', 2)])],
]);

it('never echoes a question in an error', function () {
    $this->artisan('eval:questions', [
        '--results' => $this->results, '--dataset' => $this->dataset,
        '--questions' => questionsFile([[...question('q1', 'pay_bills', 1), 'question' => 'CPF 123.456.789-00']]),
    ])->doesntExpectOutputToContain('123.456.789-00')->assertFailed();
});

it('scores open_bills questions on the bills of bills.csv only, and rolls them back', function () {
    $outside = Bill::create(['counterparty' => 'CONTA FORA', 'amount_cents' => 777, 'due_on' => '2026-12-01']);
    fakeOllamaChat([ollamaToolCall('open_bills', ['due_before' => '2026-12-31']), ollamaText('Você tem R$ 387,90 em aberto.')]);

    $run = runQuestions([question('q1', 'open_bills', 38790, ['due_before' => '2026-12-31'])])[0];

    expect($run['questions'][0])->toMatchArray(['tools' => ['open_bills'], 'tool_ok' => true, 'value_ok' => true])
        ->and(Bill::pluck('id')->all())->toBe([$outside->id]);
});

it('fails without bills.csv in the dataset', function () {
    unlink("{$this->dataset}/bills.csv");

    $this->artisan('eval:questions', [
        '--dataset' => $this->dataset, '--results' => $this->results,
        '--questions' => questionsFile([question('q1', 'sum_by_category', 3050)]),
    ])->assertFailed();
});

it('fails on an invalid bill row, naming only the line', function (string $row) {
    file_put_contents("{$this->dataset}/bills.csv", "counterparty;amount_cents;due_on;direction;status\n$row\n");
    $before = [Transaction::count(), Bill::count()];

    $this->artisan('eval:questions', [
        '--dataset' => $this->dataset, '--results' => $this->results,
        '--questions' => questionsFile([question('q1', 'sum_by_category', 3050)]),
    ])->expectsOutputToContain('Invalid bill at line 2')->doesntExpectOutputToContain('SEGREDO')->assertFailed();

    expect([Transaction::count(), Bill::count()])->toBe($before);
})->with([
    'cents with comma' => ['SEGREDO;387,90;2026-12-28;out;open'],
    'zero cents' => ['SEGREDO;0;2026-12-28;out;open'],
    'bad date' => ['SEGREDO;100;28/12/2026;out;open'],
    'bad direction' => ['SEGREDO;100;2026-12-28;both;open'],
    'bad status' => ['SEGREDO;100;2026-12-28;out;late'],
    'missing column' => ['SEGREDO;100;2026-12-28;out'],
    'blank counterparty' => [' ;100;2026-12-28;out;open'],
]);
