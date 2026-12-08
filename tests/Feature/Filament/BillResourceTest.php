<?php

use App\Actions\ReconcileBills;
use App\Filament\Resources\Bills\Pages\CreateBill;
use App\Filament\Resources\Bills\Pages\EditBill;
use App\Filament\Resources\Bills\Pages\ListBills;
use App\Models\Bill;
use App\Models\Import;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    $this->import = Import::create(['file_name' => 'x.csv', 'file_hash' => str_repeat('a', 64), 'account' => 'Banco Falso 0001', 'status' => 'done']);
});

/** @param array<string, mixed> $overrides */
function panelBill(string $counterparty, array $overrides = []): Bill
{
    return Bill::create(['counterparty' => $counterparty, 'amount_cents' => 38790, 'due_on' => '2026-12-10', ...$overrides]);
}

/** @param array<string, mixed> $overrides */
function panelLine(string $description, array $overrides = []): Transaction
{
    return Transaction::create([
        'import_id' => test()->import->id, 'occurred_on' => '2026-12-11', 'description_raw' => $description,
        'description_normalized' => Transaction::normalizeDescription($description), 'amount_cents' => 38790,
        'direction' => 'out', 'fingerprint' => bin2hex(random_bytes(32)), ...$overrides,
    ]);
}

it('lists the bills with amount in BRL, due date, direction, status and the reconciled transaction', function () {
    $paid = panelBill('Enel SP', ['amount_cents' => 123456, 'status' => 'paid']);
    $transaction = panelLine('PAG BOLETO ENEL SP', ['amount_cents' => 123456, 'occurred_on' => '2026-12-09']);
    Reconciliation::create(['bill_id' => $paid->id, 'transaction_id' => $transaction->id, 'method' => 'exact', 'score' => 1]);
    $open = panelBill('Cliente Alfa', ['amount_cents' => 5, 'direction' => 'in', 'due_on' => '2027-01-05']);

    Livewire::test(ListBills::class)
        ->assertCanSeeTableRecords([$paid, $open])
        ->assertSee('Enel SP')
        ->assertSee('R$ 1.234,56')
        ->assertSee('R$ 0,05')
        ->assertSee('10/12/2026')
        ->assertSee('05/01/2027')
        ->assertSee('A pagar')
        ->assertSee('A receber')
        ->assertSee('Paga')
        ->assertSee('Em aberto')
        ->assertSee('09/12/2026 · PAG BOLETO ENEL SP');
});

it('filters by status', function () {
    $open = panelBill('Enel SP');
    $paid = panelBill('Vivo Fibra', ['status' => 'paid']);

    Livewire::test(ListBills::class)
        ->filterTable('status', 'open')
        ->assertCanSeeTableRecords([$open])
        ->assertCanNotSeeTableRecords([$paid]);
});

it('creates a bill from reais typed in Brazilian format, stored as cents', function () {
    Livewire::test(CreateBill::class)
        ->fillForm(['counterparty' => 'Imobiliária Centro', 'amount_cents' => '4.000,10', 'due_on' => '2027-01-05', 'direction' => 'out'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Bill::sole()->only('counterparty', 'amount_cents', 'direction', 'status'))
        ->toBe(['counterparty' => 'Imobiliária Centro', 'amount_cents' => 400010, 'direction' => 'out', 'status' => 'open'])
        ->and(Bill::sole()->due_on->toDateString())->toBe('2027-01-05');
});

it('rejects an amount that is not reais in Brazilian format, or zero', function (string $amount) {
    Livewire::test(CreateBill::class)
        ->fillForm(['counterparty' => 'Enel SP', 'amount_cents' => $amount, 'due_on' => '2027-01-05', 'direction' => 'out'])
        ->call('create')
        ->assertHasFormErrors(['amount_cents']);

    expect(Bill::count())->toBe(0);
})->with(['12.50', 'abc', '-5,00', '0,00']);

it('requires counterparty, amount, due date and direction', function () {
    Livewire::test(CreateBill::class)
        ->fillForm(['counterparty' => '', 'amount_cents' => '', 'due_on' => null, 'direction' => null])
        ->call('create')
        ->assertHasFormErrors(['counterparty' => 'required', 'amount_cents' => 'required', 'due_on' => 'required', 'direction' => 'required']);
});

it('edits a bill showing the amount in reais', function () {
    $bill = panelBill('Enel SP', ['amount_cents' => 123456]);

    Livewire::test(EditBill::class, ['record' => $bill->getRouteKey()])
        ->assertSchemaStateSet(['amount_cents' => '1.234,56'])
        ->fillForm(['amount_cents' => '1.234,57'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($bill->fresh()->amount_cents)->toBe(123457);
});

it('only lets open bills be edited or deleted', function () {
    $paid = panelBill('Enel SP', ['status' => 'paid']);
    $open = panelBill('Vivo Fibra');

    Livewire::test(ListBills::class)
        ->assertActionHidden(TestAction::make('edit')->table($paid))
        ->assertActionHidden(TestAction::make('delete')->table($paid))
        ->assertActionVisible(TestAction::make('edit')->table($open))
        ->assertActionVisible(TestAction::make('delete')->table($open));
});

it('refuses the edit page of a paid bill', function () {
    $paid = panelBill('Enel SP', ['status' => 'paid']);

    Livewire::test(EditBill::class, ['record' => $paid->getRouteKey()])->assertForbidden();
});

it('reconciles now and says how many bills were reconciled', function () {
    $bill = panelBill('Enel SP');
    panelLine('PAG BOLETO ENEL SP');

    Livewire::test(ListBills::class)
        ->callAction('reconcile')
        ->assertNotified('1 conta conciliada');

    expect($bill->fresh()->status)->toBe('paid');
});

it('says none or the plural when reconciling now', function () {
    Livewire::test(ListBills::class)
        ->callAction('reconcile')
        ->assertNotified('Nenhuma conta conciliada');

    panelBill('Enel SP');
    panelLine('PAG BOLETO ENEL SP');
    panelBill('Sabesp', ['amount_cents' => 10000]);
    panelLine('PAG BOLETO SABESP', ['amount_cents' => 10000]);

    Livewire::test(ListBills::class)
        ->callAction('reconcile')
        ->assertNotified('2 contas conciliadas');
});

it('labels the manual reconciliation submit button Conciliar', function () {
    $bill = panelBill('Enel SP');
    panelLine('PAG BOLETO ENEL SP');

    $page = Livewire::test(ListBills::class)->mountAction(TestAction::make('reconcileManually')->table($bill));

    expect($page->instance()->getMountedAction()->getModalSubmitActionLabel())->toBe('Conciliar');
});

it('reconciles manually with one of the candidates', function () {
    $bill = panelBill('Enel SP');
    $first = panelLine('PAG BOLETO ENEL SP', ['occurred_on' => '2026-12-09']);
    $chosen = panelLine('PAG BOLETO ENEL SP', ['occurred_on' => '2026-12-11']);

    Livewire::test(ListBills::class)
        ->mountAction(TestAction::make('reconcileManually')->table($bill))
        ->assertFormFieldExists('transaction_id', 'mountedActionSchema0', fn (Radio $field) => $field->getOptions() === [
            $first->id => '09/12/2026 · PAG BOLETO ENEL SP · R$ 387,90',
            $chosen->id => '11/12/2026 · PAG BOLETO ENEL SP · R$ 387,90',
        ])
        ->setActionData(['transaction_id' => $chosen->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(Reconciliation::sole()->only('bill_id', 'transaction_id', 'method'))
        ->toBe(['bill_id' => $bill->id, 'transaction_id' => $chosen->id, 'method' => 'manual'])
        ->and($bill->fresh()->status)->toBe('paid');
});

it('rejects a manual choice that is not a candidate', function () {
    $bill = panelBill('Enel SP');
    panelLine('PAG BOLETO ENEL SP');
    $other = panelLine('PAG BOLETO ENEL SP', ['amount_cents' => 100]);

    Livewire::test(ListBills::class)
        ->callAction(TestAction::make('reconcileManually')->table($bill), data: ['transaction_id' => $other->id])
        ->assertHasActionErrors(['transaction_id']);

    expect(Reconciliation::count())->toBe(0);
});

it('offers manual reconciliation only on open bills with candidates', function () {
    $paid = panelBill('Enel SP', ['status' => 'paid']);
    $lonely = panelBill('Vivo Fibra', ['amount_cents' => 12990]);
    $withCandidate = panelBill('Cemig');
    panelLine('PAG BOLETO QUALQUER');

    Livewire::test(ListBills::class)
        ->assertActionHidden(TestAction::make('reconcileManually')->table($paid))
        ->assertActionDisabled(TestAction::make('reconcileManually')->table($lonely))
        ->assertActionEnabled(TestAction::make('reconcileManually')->table($withCandidate));
});

it('renders a malicious description escaped', function () {
    $bill = panelBill('Enel SP', ['status' => 'paid']);
    $transaction = panelLine('<script>alert(1)</script>');
    Reconciliation::create(['bill_id' => $bill->id, 'transaction_id' => $transaction->id, 'method' => 'manual', 'score' => 1]);

    Livewire::test(ListBills::class)
        ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->assertDontSeeHtml('<script>alert(1)</script>');
});

// One locale per test: the panel keeps its navigation for the whole process, and each real request is a new one.
it('shows the bills screen in pt-BR by default', function () {
    panelBill('Enel SP');

    $this->get('/admin/bills')->assertOk()
        ->assertSee('Contas')->assertSee('Conciliar agora')->assertSee('Nova conta')->assertSee('Contraparte')
        ->assertSee('A pagar')->assertSee('Em aberto')->assertSee('Conciliar manualmente');
    $this->get('/admin/bills/create')->assertOk()->assertSee('Valor (R$)')->assertSee('Vencimento');
});

it('shows the bills screen in English when chosen', function () {
    panelBill('Enel SP');

    $this->withSession(['locale' => 'en'])->get('/admin/bills')->assertOk()
        ->assertSee('Bills')->assertSee('Reconcile now')->assertSee('New bill')->assertSee('Counterparty')
        ->assertSee('To pay')->assertSee('Open')->assertSee('Reconcile manually')
        ->assertDontSee('Contraparte')->assertDontSee('Em aberto')->assertDontSee('Conciliar agora');
    $this->withSession(['locale' => 'en'])->get('/admin/bills/create')->assertOk()
        ->assertSee('Amount (R$)')->assertSee('Due date')->assertDontSee('Vencimento');
});

it('says the reconcile count and refuses a non-candidate in English when chosen', function () {
    app()->setLocale('en');
    $bill = panelBill('Fornecedor Sem Par');
    $other = panelLine('PIX ENVIADO OUTRO', ['amount_cents' => 1]);

    Livewire::test(ListBills::class)->callAction('reconcile');
    Notification::assertNotified('No bills reconciled');

    expect(fn () => app(ReconcileBills::class)->manually($bill, $other->id))
        ->toThrow(ValidationException::class, 'Pick one of the candidate transactions.');
});
