<?php

use App\Filament\Resources\Imports\ImportResource;
use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Filament\Resources\Imports\Pages\ListImports;
use App\Jobs\ParseImport;
use App\Models\Import;
use App\Models\User;
use Filament\Forms\Components\Select;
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
        ->fillForm(['file' => $file, 'account' => ImportResource::NEW_ACCOUNT, 'new_account' => 'Banco Falso 0001'])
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
        ->fillForm(['file' => $file, 'account' => ImportResource::NEW_ACCOUNT, 'new_account' => 'Banco Falso 0001'])
        ->call('create')
        ->assertHasFormErrors(['file'])
        ->assertSee('O cabeçalho precisa começar com data;descricao;valor.');

    expect(Import::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses a file that is not .csv before reaching the import', function () {
    $file = UploadedFile::fake()->createWithContent('extrato.txt', STATEMENT_HEADER);

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => ImportResource::NEW_ACCOUNT, 'new_account' => 'Banco Falso 0001'])
        ->call('create')
        ->assertHasFormErrors(['file']);

    expect(Import::count())->toBe(0);
});

it('requires the account', function () {
    $file = UploadedFile::fake()->createWithContent('extrato.csv', STATEMENT_HEADER);

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => null])
        ->call('create')
        ->assertHasFormErrors(['account' => 'required']);
});

it('requires the name of a new account', function () {
    $file = UploadedFile::fake()->createWithContent('extrato.csv', STATEMENT_HEADER);

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => ImportResource::NEW_ACCOUNT, 'new_account' => ''])
        ->call('create')
        ->assertHasFormErrors(['new_account' => 'required']);

    expect(Import::count())->toBe(0);
});

it('offers the accounts already used, sorted and once each, plus Nova conta', function () {
    foreach (['Banco Falso 0002', 'Banco Falso 0001', 'Banco Falso 0002'] as $account) {
        Import::create(['file_name' => 'x.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => $account]);
    }

    Livewire::test(CreateImport::class)
        ->assertFormFieldExists('account', fn (Select $field) => $field->getOptions() === [
            'Banco Falso 0001' => 'Banco Falso 0001',
            'Banco Falso 0002' => 'Banco Falso 0002',
            ImportResource::NEW_ACCOUNT => 'Nova conta…',
        ])
        ->assertFormSet(['account' => null])
        ->assertFormFieldHidden('new_account');
});

it('starts on Nova conta when there is no account yet', function () {
    Livewire::test(CreateImport::class)
        ->assertFormSet(['account' => ImportResource::NEW_ACCOUNT])
        ->assertFormFieldVisible('new_account');
});

it('imports into an account picked from the list', function () {
    Import::create(['file_name' => 'x.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Banco Falso 0001']);
    $file = UploadedFile::fake()->createWithContent('extrato.csv', STATEMENT_HEADER."01/07/2026;PAG BOLETO FICTICIO;-10,00;\n");

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => 'Banco Falso 0001'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Import::where('account', 'Banco Falso 0001')->count())->toBe(2);
});

it('refuses an account that is not in the list', function () {
    $file = UploadedFile::fake()->createWithContent('extrato.csv', STATEMENT_HEADER);

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => 'Conta Inventada'])
        ->call('create')
        ->assertHasFormErrors(['account']);

    expect(Import::count())->toBe(0);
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

// One locale per test: the panel keeps its navigation for the whole process, and each real request is a new one.
it('shows the imports screen in pt-BR by default', function () {
    Import::create(['file_name' => 'extrato.csv', 'file_hash' => str_repeat('a', 64), 'account' => 'Banco Falso 0001', 'status' => 'done']);

    $this->get('/admin/imports')->assertOk()
        ->assertSee('Importações')->assertSee('Enviar extrato')->assertSee('Arquivo')->assertSee('Duplicadas')->assertSee('Concluída');
    $this->get('/admin/imports/create')->assertOk()->assertSee('Extrato (CSV)')->assertSee('Nova conta…');
});

it('shows the imports screen in English when chosen', function () {
    Import::create(['file_name' => 'extrato.csv', 'file_hash' => str_repeat('a', 64), 'account' => 'Banco Falso 0001', 'status' => 'done']);

    $this->withSession(['locale' => 'en'])->get('/admin/imports')->assertOk()
        ->assertSee('Imports')->assertSee('Upload statement')->assertSee('File')->assertSee('Duplicated rows')->assertSee('Done')
        ->assertDontSee('Importações')->assertDontSee('Concluída');
    $this->withSession(['locale' => 'en'])->get('/admin/imports/create')->assertOk()
        ->assertSee('Statement (CSV)')->assertSee('New account…')->assertDontSee('Nova conta…');
});

it('shows the ImportStatement message in English when chosen', function () {
    app()->setLocale('en');
    $file = UploadedFile::fake()->createWithContent('extrato.csv', "foo;bar\n1;2\n");

    Livewire::test(CreateImport::class)
        ->fillForm(['file' => $file, 'account' => ImportResource::NEW_ACCOUNT, 'new_account' => 'Banco Falso 0001'])
        ->call('create')
        ->assertHasFormErrors(['file'])
        ->assertSee('The header must start with data;descricao;valor.');
});
