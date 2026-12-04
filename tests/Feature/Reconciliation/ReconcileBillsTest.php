<?php

use App\Actions\ImportStatement;
use App\Actions\ReconcileBills;
use App\Jobs\CategorizeBatch;
use App\Models\Bill;
use App\Models\Import;
use App\Models\Reconciliation;
use App\Models\Transaction;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->import = Import::create(['file_name' => 'x.csv', 'file_hash' => str_repeat('a', 64), 'account' => 'Banco Falso 0001', 'status' => 'done']);
});

/** @param array<string, mixed> $overrides */
function openBill(string $counterparty, int $cents = 38790, string $dueOn = '2026-12-10', array $overrides = []): Bill
{
    return Bill::create(['counterparty' => $counterparty, 'amount_cents' => $cents, 'due_on' => $dueOn, ...$overrides]);
}

/** @param array<string, mixed> $overrides */
function statementLine(string $description, int $cents = 38790, string $on = '2026-12-10', array $overrides = []): Transaction
{
    return Transaction::create([
        'import_id' => test()->import->id,
        'occurred_on' => $on,
        'description_raw' => $description,
        'description_normalized' => Transaction::normalizeDescription($description),
        'amount_cents' => $cents,
        'direction' => 'out',
        'fingerprint' => bin2hex(random_bytes(32)),
        ...$overrides,
    ]);
}

it('reconciles a bill with its one similar candidate as exact and marks it paid', function () {
    $bill = openBill('Enel SP');
    $transaction = statementLine('PAG BOLETO ENEL SP', on: '2026-12-12');

    expect(app(ReconcileBills::class)->handle())->toBe(1);

    $reconciliation = Reconciliation::sole();
    expect($reconciliation->bill_id)->toBe($bill->id)
        ->and($reconciliation->transaction_id)->toBe($transaction->id)
        ->and($reconciliation->method)->toBe('exact')
        ->and($reconciliation->score)->toBe('1.00')
        ->and($bill->fresh()->status)->toBe('paid');
});

it('stores the similarity as the score, with 2 decimals', function () {
    openBill('Alfa Comercio Alimentos');
    statementLine('PAG BOLETO ALFA COMERCIO');

    app(ReconcileBills::class)->handle();

    expect(Reconciliation::sole()->score)->toBe('0.67');
});

it('only takes candidates within 3 days of the due date', function (string $on, bool $matches) {
    openBill('Enel SP', dueOn: '2026-12-10');
    statementLine('PAG BOLETO ENEL SP', on: $on);

    expect(app(ReconcileBills::class)->handle())->toBe($matches ? 1 : 0);
})->with([
    '3 days before' => ['2026-12-07', true],
    '3 days after' => ['2026-12-13', true],
    '4 days before' => ['2026-12-06', false],
    '4 days after' => ['2026-12-14', false],
]);

it('only takes candidates with the exact amount', function () {
    openBill('Enel SP', 38790);
    statementLine('PAG BOLETO ENEL SP', 38791);
    statementLine('PAG BOLETO ENEL SP', 38789);

    expect(app(ReconcileBills::class)->handle())->toBe(0);
});

it('matches a receivable with money in and a payable with money out', function () {
    $receivable = openBill('Cliente Alfa', 250000, overrides: ['direction' => 'in']);
    statementLine('PIX ENVIADO CLIENTE ALFA', 250000);
    $in = statementLine('PIX RECEBIDO CLIENTE ALFA', 250000, overrides: ['direction' => 'in']);

    app(ReconcileBills::class)->handle();

    expect(Reconciliation::sole()->only('bill_id', 'transaction_id'))->toBe(['bill_id' => $receivable->id, 'transaction_id' => $in->id]);
});

it('ignores a candidate whose counterparty is not similar', function () {
    $bill = openBill('Enel SP');
    statementLine('PAG BOLETO CEMIG');

    expect(app(ReconcileBills::class)->handle())->toBe(0)
        ->and($bill->fresh()->status)->toBe('open');
});

it('picks the similar one when only one of the candidates is similar', function () {
    openBill('Enel SP');
    statementLine('PAG BOLETO CEMIG');
    $enel = statementLine('PAG BOLETO ENEL SP');

    app(ReconcileBills::class)->handle();

    expect(Reconciliation::sole()->transaction_id)->toBe($enel->id);
});

it('leaves the bill for manual choice when two candidates are similar', function () {
    $bill = openBill('Enel SP');
    statementLine('PAG BOLETO ENEL SP', on: '2026-12-09');
    statementLine('PAG BOLETO ENEL SP', on: '2026-12-11');

    expect(app(ReconcileBills::class)->handle())->toBe(0)
        ->and(Reconciliation::count())->toBe(0)
        ->and($bill->fresh()->status)->toBe('open');
});

it('never gives one transaction to two bills in the same run', function () {
    $first = openBill('Enel SP', dueOn: '2026-12-09');
    $second = openBill('Enel SP', dueOn: '2026-12-11');
    statementLine('PAG BOLETO ENEL SP', on: '2026-12-10');

    expect(app(ReconcileBills::class)->handle())->toBe(0)
        ->and($first->fresh()->status)->toBe('open')
        ->and($second->fresh()->status)->toBe('open');
});

it('skips paid bills and already reconciled transactions', function () {
    $paid = openBill('Enel SP', overrides: ['status' => 'paid']);
    $used = statementLine('PAG BOLETO ENEL SP');
    Reconciliation::create(['bill_id' => $paid->id, 'transaction_id' => $used->id, 'method' => 'manual', 'score' => 1]);
    $open = openBill('Enel SP');

    expect(app(ReconcileBills::class)->handle())->toBe(0)
        ->and($open->fresh()->status)->toBe('open')
        ->and(Reconciliation::count())->toBe(1);
});

it('reconciles several bills in one run and is a no-op the second time', function () {
    openBill('Enel SP', 38790);
    openBill('Vivo Fibra', 12990, '2026-12-20');
    statementLine('PAG BOLETO ENEL SP', 38790);
    statementLine('DEBITO AUTOMATICO VIVO FIBRA', 12990, '2026-12-20');

    expect(app(ReconcileBills::class)->handle())->toBe(2)
        ->and(app(ReconcileBills::class)->handle())->toBe(0)
        ->and(Reconciliation::count())->toBe(2)
        ->and(Bill::where('status', 'paid')->count())->toBe(2);
});

it('lists the candidates of a bill by date, similar or not', function () {
    $bill = openBill('Enel SP');
    $late = statementLine('PAG BOLETO CEMIG', on: '2026-12-12');
    $early = statementLine('PAG BOLETO ENEL SP', on: '2026-12-08');
    statementLine('PAG BOLETO ENEL SP', 1);

    expect(app(ReconcileBills::class)->candidates($bill)->pluck('id')->all())->toBe([$early->id, $late->id]);
});

it('reconciles manually with a chosen candidate, score 1.00', function () {
    $bill = openBill('Enel SP');
    statementLine('PAG BOLETO ENEL SP', on: '2026-12-09');
    $chosen = statementLine('PAG BOLETO ENEL SP', on: '2026-12-11');

    $reconciliation = app(ReconcileBills::class)->manually($bill, $chosen->id);

    expect($reconciliation->fresh()->only('bill_id', 'transaction_id', 'method', 'score'))
        ->toBe(['bill_id' => $bill->id, 'transaction_id' => $chosen->id, 'method' => 'manual', 'score' => '1.00'])
        ->and($bill->fresh()->status)->toBe('paid');
});

it('accepts a candidate that is not similar in the manual choice', function () {
    $bill = openBill('Enel SP');
    $other = statementLine('PAG BOLETO DISTRIBUIDORA DE ENERGIA');

    app(ReconcileBills::class)->manually($bill, $other->id);

    expect(Reconciliation::sole()->transaction_id)->toBe($other->id);
});

it('rejects a manual choice that is not a candidate', function (Transaction $transaction) {
    $bill = openBill('Enel SP');

    expect(fn () => app(ReconcileBills::class)->manually($bill, $transaction->id))->toThrow(ValidationException::class);
    expect(Reconciliation::where('bill_id', $bill->id)->count())->toBe(0)
        ->and($bill->fresh()->status)->toBe('open');
})->with([
    'other amount' => fn () => statementLine('PAG BOLETO ENEL SP', 100),
    'too far from the due date' => fn () => statementLine('PAG BOLETO ENEL SP', on: '2026-12-20'),
    'other direction' => fn () => statementLine('PIX RECEBIDO ENEL SP', overrides: ['direction' => 'in']),
    'already reconciled' => function () {
        $transaction = statementLine('PAG BOLETO ENEL SP');
        $paid = openBill('Enel SP', overrides: ['status' => 'paid']);
        Reconciliation::create(['bill_id' => $paid->id, 'transaction_id' => $transaction->id, 'method' => 'manual', 'score' => 1]);

        return $transaction;
    },
    'nonexistent' => fn () => (new Transaction)->forceFill(['id' => 999999]),
]);

it('rejects a manual reconciliation of a paid bill', function () {
    $bill = openBill('Enel SP', overrides: ['status' => 'paid']);
    $transaction = statementLine('PAG BOLETO ENEL SP');

    app(ReconcileBills::class)->manually($bill, $transaction->id);
})->throws(ValidationException::class);

it('reconciles at the end of a statement import', function () {
    Storage::fake('local');
    Queue::fake([CategorizeBatch::class]);
    $bill = openBill('Enel SP', 38790, '2026-12-10');

    app(ImportStatement::class)->handle(tempCsv(STATEMENT_HEADER."11/12/2026;PAG BOLETO ENEL SP;-387,90;Energia\n"), 'Banco Falso 0001');

    expect($bill->fresh()->status)->toBe('paid')
        ->and(Reconciliation::sole()->method)->toBe('exact');
});

it('keeps the import done when the reconciliation fails, logging only the import id and the exception class', function () {
    Storage::fake('local');
    Queue::fake([CategorizeBatch::class]);
    Log::spy();
    $this->mock(ReconcileBills::class)->shouldReceive('handle')->andThrow(new RuntimeException('PAG BOLETO ENEL SP'));

    $import = app(ImportStatement::class)->handle(tempCsv(STATEMENT_HEADER."11/12/2026;PAG BOLETO ENEL SP;-387,90;Energia\n"), 'Banco Falso 0001');

    expect($import->fresh()->status)->toBe('done');
    Log::shouldHaveReceived('error')->once()->with('Reconciliation failed', ['import_id' => $import->id, 'exception' => RuntimeException::class]);
});
