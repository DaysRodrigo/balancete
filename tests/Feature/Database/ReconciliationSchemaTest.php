<?php

use App\Models\Bill;
use App\Models\Import;
use App\Models\Reconciliation;
use App\Models\Transaction;
use Illuminate\Database\QueryException;

function schemaTransaction(string $fingerprint): Transaction
{
    $import = Import::firstOrCreate(
        ['file_hash' => str_repeat('a', 64)],
        ['file_name' => 'x.csv', 'account' => 'Banco Falso 0001', 'status' => 'done'],
    );

    return Transaction::create([
        'import_id' => $import->id, 'occurred_on' => '2026-12-10', 'description_raw' => 'PAG BOLETO CEMIG',
        'description_normalized' => 'pag boleto cemig', 'amount_cents' => 100, 'direction' => 'out',
        'fingerprint' => str_repeat($fingerprint, 64),
    ]);
}

it('defaults a bill to out (payable)', function () {
    $bill = Bill::create(['counterparty' => 'CEMIG', 'amount_cents' => 100, 'due_on' => '2026-12-10']);

    expect($bill->fresh()->direction)->toBe('out');
});

it('accepts in and out as bill direction', function (string $direction) {
    $bill = Bill::create(['counterparty' => 'CEMIG', 'amount_cents' => 100, 'due_on' => '2026-12-10', 'direction' => $direction]);

    expect($bill->fresh()->direction)->toBe($direction);
})->with(['in', 'out']);

it('rejects an unknown bill direction at the database', function () {
    Bill::create(['counterparty' => 'CEMIG', 'amount_cents' => 100, 'due_on' => '2026-12-10', 'direction' => 'both']);
})->throws(QueryException::class, 'bills_direction_check');

it('reconciles a transaction with one bill at most', function () {
    $transaction = schemaTransaction('b');
    $first = Bill::create(['counterparty' => 'CEMIG', 'amount_cents' => 100, 'due_on' => '2026-12-10']);
    $second = Bill::create(['counterparty' => 'CEMIG', 'amount_cents' => 100, 'due_on' => '2026-12-10']);
    Reconciliation::create(['transaction_id' => $transaction->id, 'bill_id' => $first->id, 'method' => 'manual', 'score' => 1]);

    Reconciliation::create(['transaction_id' => $transaction->id, 'bill_id' => $second->id, 'method' => 'manual', 'score' => 1]);
})->throws(QueryException::class, 'unique');

it('reconciles a bill with one transaction at most', function () {
    $bill = Bill::create(['counterparty' => 'CEMIG', 'amount_cents' => 100, 'due_on' => '2026-12-10']);
    Reconciliation::create(['transaction_id' => schemaTransaction('b')->id, 'bill_id' => $bill->id, 'method' => 'manual', 'score' => 1]);

    Reconciliation::create(['transaction_id' => schemaTransaction('c')->id, 'bill_id' => $bill->id, 'method' => 'manual', 'score' => 1]);
})->throws(QueryException::class, 'unique');

it('links a reconciliation to its bill and transaction both ways', function () {
    $transaction = schemaTransaction('b');
    $bill = Bill::create(['counterparty' => 'CEMIG', 'amount_cents' => 100, 'due_on' => '2026-12-10']);
    $reconciliation = Reconciliation::create(['transaction_id' => $transaction->id, 'bill_id' => $bill->id, 'method' => 'exact', 'score' => 0.67]);

    expect($reconciliation->fresh()->score)->toBe('0.67')
        ->and($bill->reconciliation->transaction->is($transaction))->toBeTrue()
        ->and($transaction->reconciliation->bill->is($bill))->toBeTrue();
});
