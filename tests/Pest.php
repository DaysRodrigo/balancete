<?php

use App\Actions\ImportStatement;
use App\Ai\Categorization;
use App\Ai\Categorizer;
use App\Ai\Embedder;
use App\Jobs\CategorizeBatch;
use App\Models\Category;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeCategorizer;
use Tests\Fakes\FakeEmbedder;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

const STATEMENT_HEADER = "data;descricao;valor;categoria\n";

function tempCsv(string $content, string $name = 'extrato.csv'): string
{
    $dir = sys_get_temp_dir().'/import-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents("$dir/$name", $content);

    return "$dir/$name";
}

function fakeEmbedder(): FakeEmbedder
{
    return app()->instance(Embedder::class, new FakeEmbedder);
}

/** @param  list<Categorization|Throwable>  $responses */
function fakeCategorizer(array $responses = []): FakeCategorizer
{
    return app()->instance(Categorizer::class, new FakeCategorizer($responses));
}

const HISTORY_CSV = __DIR__.'/../evals/dataset/history.csv';

/** @return list<array{data: string, descricao: string, valor: string, categoria: string, date: string, cents: int}> signed cents */
function historyRows(): array
{
    $lines = array_slice(file(HISTORY_CSV, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1);

    return array_map(function (string $line) {
        [$data, $descricao, $valor, $categoria] = explode(';', $line);
        [$d, $m, $y] = explode('/', $data);

        return [
            'data' => $data,
            'descricao' => $descricao,
            'valor' => $valor,
            'categoria' => $categoria,
            'date' => "$y-$m-$d",
            'cents' => (int) str_replace([',', '.'], '', $valor),
        ];
    }, $lines);
}

/**
 * Loads history.csv through the real import path (ParseImport runs sync) under one
 * account, then labels every transaction with the CSV's "categoria" as a user would.
 */
function importHistoryDataset(): void
{
    Storage::fake('local');
    Queue::fake([CategorizeBatch::class]);
    (new CategorySeeder)->run();

    $import = app(ImportStatement::class)->handle(HISTORY_CSV, 'Banco Falso 0001');
    $categories = Category::pluck('id', 'name');
    $transactions = Transaction::where('import_id', $import->id)->orderBy('id')->get();
    $rows = historyRows();

    expect($transactions)->toHaveCount(count($rows));

    foreach ($transactions as $i => $transaction) {
        expect($transaction->occurred_on->toDateString())->toBe($rows[$i]['date']);
        $transaction->labelByUser($categories[$rows[$i]['categoria']], 'dataset');
    }
}

/**
 * Prism::fake() returns canned responses without running tools, so the tool loop is
 * driven by a fake Ollama HTTP API instead: Prism's real Ollama handler parses the
 * tool calls and runs our handlers on the test database. Nothing leaves the process.
 */
function ollamaToolCall(string $name, array $arguments): array
{
    return [
        'model' => 'qwen2.5:3b',
        'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
            ['function' => ['name' => $name, 'arguments' => $arguments]],
        ]],
        'done' => true,
        'done_reason' => 'stop',
        'prompt_eval_count' => 300,
        'eval_count' => 20,
    ];
}

function ollamaText(string $text): array
{
    return [
        'model' => 'qwen2.5:3b',
        'message' => ['role' => 'assistant', 'content' => $text],
        'done' => true,
        'done_reason' => 'stop',
        'prompt_eval_count' => 500,
        'eval_count' => 30,
    ];
}

/** @param list<array<string, mixed>> $responses */
function fakeOllamaChat(array $responses): void
{
    $sequence = Http::sequence();
    foreach ($responses as $response) {
        $sequence->push($response);
    }

    Http::fake(['*/api/chat' => $sequence]);
}

/** The messages Prism sent in the n-th /api/chat request. */
function chatMessages(int $n): array
{
    return Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/api/chat'))[$n][0]->data()['messages'];
}

/** Official check-digit test for an 11-digit CPF or 14-digit CNPJ. */
function hasValidCheckDigits(string $digits): bool
{
    $weights = strlen($digits) === 11
        ? [[10, 9, 8, 7, 6, 5, 4, 3, 2], [11, 10, 9, 8, 7, 6, 5, 4, 3, 2]]
        : [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]];

    foreach ($weights as $w) {
        $sum = 0;
        foreach ($w as $i => $weight) {
            $sum += (int) $digits[$i] * $weight;
        }
        $check = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
        if ((int) $digits[count($w)] !== $check) {
            return false;
        }
    }

    return true;
}
