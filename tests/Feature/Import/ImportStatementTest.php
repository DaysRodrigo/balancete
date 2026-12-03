<?php

use App\Actions\ImportStatement;
use App\Jobs\CategorizeBatch;
use App\Jobs\ParseImport;
use App\Models\Import;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function rejectedMessage(callable $callback): string
{
    try {
        $callback();
    } catch (ValidationException $e) {
        return collect($e->errors())->flatten()->implode(' ');
    }

    throw new RuntimeException('Expected the file to be rejected.');
}

beforeEach(function () {
    Storage::fake('local');
    Queue::fake([CategorizeBatch::class]);
});

it('creates a pending import, stores the file under a generated name and dispatches ParseImport', function () {
    Queue::fake();
    $content = STATEMENT_HEADER."01/07/2026;UBER *TRIP;-26,11;Transporte\n";
    $path = tempCsv($content, 'meu extrato.csv');

    $import = app(ImportStatement::class)->handle($path, 'Banco Falso 0001');

    expect($import)->toBeInstanceOf(Import::class)
        ->and($import->fresh()->status)->toBe('pending')
        ->and($import->file_name)->toBe('meu extrato.csv')
        ->and($import->file_hash)->toBe(hash('sha256', $content))
        ->and($import->account)->toBe('Banco Falso 0001')
        ->and($import->storagePath())->toBe("imports/{$import->id}.csv");
    Storage::disk('local')->assertExists($import->storagePath());
    expect(Storage::disk('local')->get($import->storagePath()))->toBe($content);
    Queue::assertPushed(ParseImport::class, fn (ParseImport $job) => $job->import->is($import));
});

it('keeps the original name only as data, never as the stored path', function () {
    Queue::fake();
    $path = tempCsv(STATEMENT_HEADER."01/07/2026;UBER *TRIP;-26,11;Transporte\n");

    $import = app(ImportStatement::class)->handle($path, 'Banco Falso 0001', '../../evil.csv');

    expect($import->file_name)->toBe('../../evil.csv');
    expect(Storage::disk('local')->allFiles())->toBe(["imports/{$import->id}.csv"]);
});

it('accepts a file without the categoria column and with a UTF-8 BOM', function () {
    Queue::fake();
    $path = tempCsv("\xEF\xBB\xBFdata;descricao;valor\n01/07/2026;UBER *TRIP;-26,11\n");

    $import = app(ImportStatement::class)->handle($path, 'Banco Falso 0001');

    expect($import->exists)->toBeTrue();
    Queue::assertPushed(ParseImport::class);
});

it('rejects an invalid file entirely, without creating an import', function (Closure $makePath, string $account, string $message) {
    Queue::fake();
    $path = $makePath();

    expect(rejectedMessage(fn () => app(ImportStatement::class)->handle($path, $account)))
        ->toContain($message);
    expect(Import::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'wrong extension' => [fn () => tempCsv(STATEMENT_HEADER, 'extrato.txt'), 'Banco Falso 0001', 'CSV'],
    'wrong header' => [fn () => tempCsv("date;description;amount\n01/07/2026;X;-1,00\n"), 'Banco Falso 0001', 'data;descricao;valor'],
    'header in other order' => [fn () => tempCsv("descricao;data;valor\nX;01/07/2026;-1,00\n"), 'Banco Falso 0001', 'data;descricao;valor'],
    'empty file' => [fn () => tempCsv(''), 'Banco Falso 0001', 'data;descricao;valor'],
    'binary content' => [fn () => tempCsv("data;descricao;valor\n\x00\x01\x02\xFF\xFE"), 'Banco Falso 0001', 'texto'],
    'invalid UTF-8 header' => [fn () => tempCsv("data;descri\xE7ao;valor\n"), 'Banco Falso 0001', 'UTF-8'],
    'over 5 MB' => [fn () => tempCsv(STATEMENT_HEADER.str_repeat('a', 5 * 1024 * 1024)), 'Banco Falso 0001', '5 MB'],
    'missing file' => [fn () => '/tmp/does-not-exist-'.bin2hex(random_bytes(4)).'.csv', 'Banco Falso 0001', 'ler'],
    'empty account' => [fn () => tempCsv(STATEMENT_HEADER), '   ', 'conta'],
    'account too long' => [fn () => tempCsv(STATEMENT_HEADER), str_repeat('x', 101), 'conta'],
    'control character in account' => [fn () => tempCsv(STATEMENT_HEADER), "Banco\x01Falso", 'conta'],
]);

it('rejects an original file name with control characters', function () {
    Queue::fake();
    $path = tempCsv(STATEMENT_HEADER);

    expect(rejectedMessage(fn () => app(ImportStatement::class)->handle($path, 'Banco Falso 0001', "extrato\n\x1B[2J.csv")))
        ->toContain('nome');
    expect(Import::count())->toBe(0);
});

it('imports from the artisan command and prints the import id', function () {
    Queue::fake();
    $path = tempCsv(STATEMENT_HEADER."01/07/2026;UBER *TRIP;-26,11;Transporte\n");

    $this->artisan('import:statement', ['file' => $path, '--account' => 'Banco Falso 0001'])
        ->expectsOutputToContain('Import #')
        ->assertSuccessful();

    expect(Import::count())->toBe(1);
    Queue::assertPushed(ParseImport::class);
});

it('fails the artisan command with the validation message for an invalid file', function () {
    Queue::fake();
    $path = tempCsv("date;description;amount\n");

    $this->artisan('import:statement', ['file' => $path, '--account' => 'Banco Falso 0001'])
        ->expectsOutputToContain('data;descricao;valor')
        ->assertFailed();

    expect(Import::count())->toBe(0);
});

it('rejects a file with more than 5000 data rows, without creating an import', function () {
    Queue::fake();
    $rows = str_repeat("01/07/2026;UBER *TRIP;-26,11\n", ImportStatement::MAX_ROWS + 1);

    $message = rejectedMessage(fn () => app(ImportStatement::class)->handle(tempCsv(STATEMENT_HEADER.$rows), 'Banco Falso 0001'));

    expect(ImportStatement::MAX_ROWS)->toBe(5000)
        ->and($message)->toContain('5000')
        ->and(Import::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('accepts exactly 5000 data rows, not counting blank lines', function () {
    Queue::fake();
    $rows = str_repeat("01/07/2026;UBER *TRIP;-26,11\n\n", ImportStatement::MAX_ROWS);

    app(ImportStatement::class)->handle(tempCsv(STATEMENT_HEADER.$rows), 'Banco Falso 0001');

    Queue::assertPushed(ParseImport::class);
});
