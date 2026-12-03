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
