<?php

use App\Actions\ImportStatement;
use App\Jobs\CategorizeBatch;
use App\Jobs\ParseImport;
use App\Models\Import;
use App\Models\Transaction;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

// The test queue connection is "sync": ImportStatement runs ParseImport right away.
function importCsv(string $rows, string $account = 'Banco Falso 0001', string $header = STATEMENT_HEADER): Import
{
    return app(ImportStatement::class)->handle(tempCsv($header.$rows), $account)->fresh();
}

beforeEach(function () {
    Storage::fake('local');
    // ParseImport still runs (sync); only the categorization it dispatches is captured.
    Queue::fake([CategorizeBatch::class]);
});

it('imports every valid row and marks the import as done', function () {
    $import = importCsv(
        "01/07/2026;UBER *TRIP;-26,11;Transporte\n".
        "04/07/2026;ESTORNO TARIFA;36,94;Outras receitas\n"
    );

    expect($import->status)->toBe('done')
        ->and($import->rows_read)->toBe(2)
        ->and($import->rows_new)->toBe(2)
        ->and($import->rows_duplicated)->toBe(0)
        ->and($import->rows_failed)->toBe(0)
        ->and(Transaction::where('import_id', $import->id)->count())->toBe(2);
});

it('stores amounts as exact positive cents with the direction from the sign', function (string $value, int $cents, string $direction) {
    importCsv("01/07/2026;PIX RECEBIDO CLIENTE FICTICIO;$value;Vendas\n");

    $transaction = Transaction::sole();
    expect($transaction->amount_cents)->toBe($cents)
        ->and($transaction->direction)->toBe($direction);
})->with([
    'negative with thousands' => ['-1.234,56', 123456, 'out'],
    'positive with thousands' => ['4.653,18', 465318, 'in'],
    'five cents' => ['0,05', 5, 'in'],
    'negative five cents' => ['-0,05', 5, 'out'],
    'one million' => ['1.000.000,00', 100000000, 'in'],
    'no thousands separator' => ['-1234,56', 123456, 'out'],
    'cents that break floats' => ['0,29', 29, 'in'],
    'large amount' => ['-12.345.678.901,99', 1234567890199, 'out'],
]);

it('keeps the raw description and stores a normalized one', function () {
    importCsv("01/07/2026;  Pagamento   CONTA de Energia ÉLÉTRICA  ;-210,00;Energia\n");

    $transaction = Transaction::sole();
    expect($transaction->description_raw)->toBe('Pagamento   CONTA de Energia ÉLÉTRICA')
        ->and($transaction->description_normalized)->toBe('pagamento conta de energia eletrica')
        ->and($transaction->occurred_on->toDateString())->toBe('2026-07-01');
});

it('computes the fingerprint from normalized account, date, signed cents, normalized description and occurrence', function () {
    importCsv("01/07/2026;UBER *TRIP;-26,11;Transporte\n", 'Banco Falso 0001');

    expect(Transaction::sole()->fingerprint)
        ->toBe(hash('sha256', 'banco falso 0001|2026-07-01|-2611|uber *trip|#1'));
});

it('creates no duplicates when the same file is imported twice', function () {
    $rows = "01/07/2026;UBER *TRIP;-26,11;Transporte\n".
        "04/07/2026;ESTORNO TARIFA;36,94;Outras receitas\n".
        "05/07/2026;PIX RECEBIDO CLIENTE FICTICIO;1.500,00;Vendas\n".
        "01/07/2026;UBER *TRIP;-26,11;Transporte\n";

    $first = importCsv($rows);
    $second = importCsv($rows);

    expect($first->rows_new)->toBe(4)
        ->and($second->status)->toBe('done')
        ->and($second->rows_read)->toBe(4)
        ->and($second->rows_new)->toBe(0)
        ->and($second->rows_duplicated)->toBe(4)
        ->and(Transaction::count())->toBe(4);
});

it('treats only differently normalized text as a new transaction', function () {
    importCsv("01/07/2026;UBER *TRIP;-26,11\n", header: "data;descricao;valor\n");
    $second = importCsv("01/07/2026;  uber   *trip ;-26,11\n", header: "data;descricao;valor\n");

    expect($second->rows_duplicated)->toBe(1)
        ->and(Transaction::count())->toBe(1);
});

it('keeps identical legitimate transactions of the same day within one file', function () {
    $import = importCsv(
        "01/07/2026;UBER *TRIP;-26,11;Transporte\n".
        "01/07/2026;UBER *TRIP;-26,11;Transporte\n"
    );

    expect($import->rows_new)->toBe(2)
        ->and(Transaction::count())->toBe(2)
        ->and(Transaction::pluck('fingerprint')->unique())->toHaveCount(2);
});

it('normalizes the account before fingerprinting but keeps it as typed', function () {
    $row = "01/07/2026;UBER *TRIP;-26,11;Transporte\n";

    $first = importCsv($row, 'Banco X');
    $second = importCsv($row, ' banco  x ');

    expect($second->rows_duplicated)->toBe(1)
        ->and(Transaction::count())->toBe(1)
        ->and($first->account)->toBe('Banco X');
});

it('does not treat the same transaction in another account as a duplicate', function () {
    $row = "01/07/2026;UBER *TRIP;-26,11;Transporte\n";

    importCsv($row, 'Banco Falso 0001');
    $other = importCsv($row, 'Banco Falso 0002');

    expect($other->rows_new)->toBe(1)
        ->and(Transaction::count())->toBe(2);
});

it('counts invalid rows as failed and still imports the good ones', function (string $badRow) {
    $import = importCsv(
        "01/07/2026;UBER *TRIP;-26,11;Transporte\n".
        $badRow."\n".
        "04/07/2026;ESTORNO TARIFA;36,94;Outras receitas\n"
    );

    expect($import->status)->toBe('done')
        ->and($import->rows_read)->toBe(3)
        ->and($import->rows_new)->toBe(2)
        ->and($import->rows_failed)->toBe(1)
        ->and(Transaction::count())->toBe(2);
})->with([
    'impossible date' => ['31/02/2026;PADARIA FICTICIA;-12,30;Alimentação'],
    'date in another format' => ['2026-07-01;PADARIA FICTICIA;-12,30;Alimentação'],
    'amount with letters' => ['01/07/2026;PADARIA FICTICIA;12,3a;Alimentação'],
    'amount with one decimal' => ['01/07/2026;PADARIA FICTICIA;-12,3;Alimentação'],
    'amount with dot decimal' => ['01/07/2026;PADARIA FICTICIA;-12.30;Alimentação'],
    'amount with misplaced thousands' => ['01/07/2026;PADARIA FICTICIA;-12.30,00;Alimentação'],
    'zero amount' => ['01/07/2026;PADARIA FICTICIA;0,00;Alimentação'],
    'amount too large for bigint' => ['01/07/2026;PADARIA FICTICIA;-99999999999999999,99;Alimentação'],
    'empty description' => ['01/07/2026;   ;-12,30;Alimentação'],
    'description over 255 chars' => ['01/07/2026;'.str_repeat('A', 256).';-12,30;Alimentação'],
    'missing columns' => ['01/07/2026;PADARIA FICTICIA'],
    'invalid UTF-8' => ["01/07/2026;PADARIA \xE7\xE3O;-12,30;Alimentação"],
    'control character in description' => ["01/07/2026;PADARIA\x07FICTICIA;-12,30;Alimentação"],
    'escape sequence in description' => ["01/07/2026;PADARIA \x1B[31mFICTICIA;-12,30;Alimentação"],
    'delete char in amount' => ["01/07/2026;PADARIA FICTICIA;-12,30\x7F;Alimentação"],
]);

it('ignores blank lines', function () {
    $import = importCsv("01/07/2026;UBER *TRIP;-26,11;Transporte\n\n\n04/07/2026;ESTORNO TARIFA;36,94;Outras receitas\n\n");

    expect($import->rows_read)->toBe(2)
        ->and($import->rows_new)->toBe(2);
});

it('stores untrusted text as plain data', function () {
    importCsv("01/07/2026;\"=HYPERLINK(\"\"x\"\"); DROP TABLE transactions;--\";-1,00\n", header: "data;descricao;valor\n");

    expect(Transaction::sole()->description_raw)->toBe('=HYPERLINK("x"); DROP TABLE transactions;--');
});

it('rejects a row with a NUL byte after the first 8 KB', function () {
    $rows = '';
    for ($i = 1; $i <= 300; $i++) {
        $rows .= sprintf("01/07/2026;PADARIA FICTICIA %03d;-12,30;Alimentação\n", $i);
    }
    expect(strlen($rows))->toBeGreaterThan(8192);

    $import = importCsv($rows."01/07/2026;PADARIA\0FICTICIA;-12,30;Alimentação\n");

    expect($import->rows_read)->toBe(301)
        ->and($import->rows_new)->toBe(300)
        ->and($import->rows_failed)->toBe(1);
});

it('imports a few thousand rows in batches', function () {
    $rows = '';
    for ($i = 1; $i <= 3000; $i++) {
        $rows .= sprintf("01/07/2026;PIX RECEBIDO CLIENTE %04d;%d,%02d\n", $i, $i, $i % 100);
    }
    $inserts = 0;
    DB::listen(function ($query) use (&$inserts) {
        if (str_starts_with($query->sql, 'insert into "transactions"')) {
            $inserts++;
        }
    });

    $import = importCsv($rows, header: "data;descricao;valor\n");

    expect($import->status)->toBe('done')
        ->and($import->rows_new)->toBe(3000)
        ->and(Transaction::count())->toBe(3000)
        ->and($inserts)->toBe(6);
});

it('rolls back every row and hides row data when the import fails midway', function () {
    // Makes row 550 fail only at the database, after the first batch of 500 went in.
    DB::statement("ALTER TABLE transactions ADD CONSTRAINT test_boom CHECK (description_normalized <> 'segredo boom')");
    $rows = '';
    for ($i = 1; $i <= 600; $i++) {
        $description = $i === 550 ? 'SEGREDO BOOM' : sprintf('PADARIA FICTICIA %03d', $i);
        $rows .= "01/07/2026;$description;-12,30\n";
    }

    $error = null;
    try {
        importCsv($rows, header: "data;descricao;valor\n");
    } catch (Throwable $e) {
        $error = $e;
    }

    $import = Import::sole();
    expect($error)->toBeInstanceOf(RuntimeException::class)
        ->and($error->getMessage())->toBe("Import #{$import->id} failed at row 600")
        ->and($error->getMessage())->not->toContain('SEGREDO')
        ->and($error->getPrevious())->toBeNull()
        ->and($import->status)->toBe('failed')
        ->and($import->rows_new)->toBe(0)
        ->and(Transaction::count())->toBe(0);
});

it('keeps the job timeout below the redis retry_after', function () {
    $job = new ParseImport(new Import);

    expect($job->timeout)->toBeGreaterThan(0)
        ->and($job->timeout)->toBeLessThan(config('queue.connections.redis.retry_after'));
});

it('marks the import as failed when the stored file is gone', function () {
    $import = Import::create([
        'file_name' => 'extrato.csv',
        'file_hash' => hash('sha256', 'x'),
        'account' => 'Banco Falso 0001',
    ]);

    try {
        ParseImport::dispatchSync($import);
    } catch (Throwable) {
        // The job rethrows so the queue records the failure.
    }

    expect($import->fresh()->status)->toBe('failed');
});

it('imports the fake history dataset with the exact sum of cents', function () {
    $csv = base_path('evals/dataset/history.csv');
    $lines = array_slice(file($csv, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1);
    $expectedSigned = array_sum(array_map(
        fn (string $line) => (int) str_replace(['.', ','], '', explode(';', $line)[2]),
        $lines,
    ));

    $import = app(ImportStatement::class)->handle($csv, 'Banco Falso 0001')->fresh();

    $signed = Transaction::query()
        ->selectRaw("coalesce(sum(case when direction = 'in' then amount_cents else -amount_cents end), 0) as total")
        ->value('total');

    expect(count($lines))->toBe(150)
        ->and($import->rows_new)->toBe(150)
        ->and($import->rows_failed)->toBe(0)
        ->and(Transaction::count())->toBe(150)
        ->and((int) $signed)->toBe($expectedSigned);
});

it('dispatches CategorizeBatch on the llm queue with the new transaction ids in chunks of 10', function () {
    $rows = '';
    for ($i = 1; $i <= 45; $i++) {
        $rows .= "01/07/2026;COMPRA FICTICIA $i;-{$i},00;Outras despesas\n";
    }

    $import = importCsv($rows);

    $ids = Transaction::where('import_id', $import->id)->orderBy('id')->pluck('id')->all();
    $batches = Queue::pushed(CategorizeBatch::class)->map(fn (CategorizeBatch $job) => $job->transactionIds)->values()->all();
    expect($batches)->toBe(array_chunk($ids, 10))
        ->and(array_map('count', $batches))->toBe([10, 10, 10, 10, 5]);
    Queue::assertPushedOn('llm', CategorizeBatch::class);
});

it('sends only the new transactions to categorization on a partial re-import', function () {
    importCsv("01/07/2026;UBER *TRIP;-26,11;Transporte\n");
    Queue::fake([CategorizeBatch::class]);

    $second = importCsv("01/07/2026;UBER *TRIP;-26,11;Transporte\n02/07/2026;POSTO FICTICIO;-100,00;Transporte\n");

    $newId = Transaction::where('description_raw', 'POSTO FICTICIO')->value('id');
    expect($second->rows_new)->toBe(1);
    Queue::assertPushed(CategorizeBatch::class, 1);
    Queue::assertPushed(CategorizeBatch::class, fn (CategorizeBatch $job) => $job->transactionIds === [$newId]);
});

it('dispatches no categorization when every row is a duplicate', function () {
    $rows = "01/07/2026;UBER *TRIP;-26,11;Transporte\n";
    importCsv($rows);
    Queue::fake([CategorizeBatch::class]);

    importCsv($rows);

    Queue::assertNotPushed(CategorizeBatch::class);
});

it('dispatches no categorization when the import fails', function () {
    $import = Import::create(['file_name' => 'extrato.csv', 'file_hash' => hash('sha256', 'gone'), 'account' => 'Banco Falso 0001']);

    try {
        (new ParseImport($import))->handle();
    } catch (Throwable) {
    }

    Queue::assertNotPushed(CategorizeBatch::class);
});

it('keeps the import done when dispatching the categorization fails, logging only the import id', function () {
    Queue::fake([ParseImport::class, CategorizeBatch::class]);
    $import = app(ImportStatement::class)->handle(tempCsv(STATEMENT_HEADER."01/07/2026;PIX JOAO DA SILVA;-26,11;Transporte\n"), 'Banco Falso 0001');
    Log::spy();
    Bus::shouldReceive('dispatch')->andThrow(new RuntimeException('redis down while sending PIX JOAO DA SILVA'));

    (new ParseImport($import))->handle();

    expect($import->fresh()->status)->toBe('done')
        ->and($import->fresh()->rows_new)->toBe(1);
    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context = []) use ($import) {
        $logged = $message.json_encode($context);

        return ($context['import_id'] ?? null) === $import->id && ! str_contains($logged, 'JOAO');
    });
});

it('parses a file by line without inserting anything, for the evals', function () {
    $import = Import::create(['file_name' => 'history.csv', 'file_hash' => str_repeat('a', 64), 'account' => 'Banco Falso 0001']);
    $path = tempCsv(STATEMENT_HEADER."01/07/2026;UBER *TRIP;-26,11;Transporte\n\n31/02/2026;INVALIDA;-1,00;Transporte\n");

    $parsed = iterator_to_array((new ParseImport($import))->parse($path));

    expect(array_keys($parsed))->toBe([2, 4])
        ->and($parsed[2][0][3])->toBe('Transporte')
        ->and($parsed[2][1]['amount_cents'])->toBe(2611)
        ->and($parsed[2][1]['import_id'])->toBe($import->id)
        ->and($parsed[4][1])->toBeNull()
        ->and(Transaction::count())->toBe(0);
});
