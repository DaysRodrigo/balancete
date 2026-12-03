<?php

use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Filament\Resources\Imports\Pages\ListImports;
use App\Jobs\ParseImport;
use App\Models\Import;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    Storage::fake('local');
    Queue::fake();
});

it('uploads a statement through ImportStatement and queues the parsing', function () {
    $file = UploadedFile::fake()->createWithContent('extrato-julho.csv', STATEMENT_HEADER."01/07/2026;PAG BOLETO FICTICIO;-10,00;\n");

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => 'Banco Falso 0001'])
        ->call('create')
        ->assertHasNoFormErrors();

    $import = Import::sole();
    expect($import->file_name)->toBe('extrato-julho.csv')
        ->and($import->account)->toBe('Banco Falso 0001')
        ->and($import->status)->toBe('pending');
    Storage::disk('local')->assertExists($import->storagePath());
    Queue::assertPushed(ParseImport::class, fn (ParseImport $job) => $job->import->is($import));
});

it('shows the ImportStatement message on the form for an invalid file', function () {
    $file = UploadedFile::fake()->createWithContent('extrato.csv', "foo;bar\n1;2\n");

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => 'Banco Falso 0001'])
        ->call('create')
        ->assertHasFormErrors(['file'])
        ->assertSee('O cabeçalho precisa começar com data;descricao;valor.');

    expect(Import::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses a file that is not .csv before reaching the import', function () {
    $file = UploadedFile::fake()->createWithContent('extrato.txt', STATEMENT_HEADER);

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => 'Banco Falso 0001'])
        ->call('create')
        ->assertHasFormErrors(['file']);

    expect(Import::count())->toBe(0);
});

it('requires the account', function () {
    $file = UploadedFile::fake()->createWithContent('extrato.csv', STATEMENT_HEADER);

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => ''])
        ->call('create')
        ->assertHasFormErrors(['account' => 'required']);
});

it('lists the imports with their counters', function () {
    $import = Import::create([
        'file_name' => 'extrato-agosto.csv',
        'file_hash' => bin2hex(random_bytes(32)),
        'account' => 'Banco Falso 0002',
        'status' => 'done',
        'rows_read' => 12,
        'rows_new' => 10,
        'rows_duplicated' => 1,
        'rows_failed' => 1,
    ]);

    Livewire::test(ListImports::class)
        ->assertCanSeeTableRecords([$import])
        ->assertSee('extrato-agosto.csv')
        ->assertSee('Banco Falso 0002');
});
