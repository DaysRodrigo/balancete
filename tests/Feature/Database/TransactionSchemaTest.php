<?php

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Pgvector\Laravel\Vector;

function makeImport(): int
{
    return DB::table('imports')->insertGetId([
        'file_name' => 'extrato-falso.ofx',
        'file_hash' => hash('sha256', 'extrato-falso'),
        'account' => 'Banco Falso 0001',
        'status' => 'done',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function transactionAttributes(array $overrides = []): array
{
    return array_merge([
        'import_id' => makeImport(),
        'occurred_on' => '2026-11-10',
        'description_raw' => 'PIX ENVIADO PADARIA FICTICIA',
        'description_normalized' => 'pix enviado padaria ficticia',
        'amount_cents' => 1250,
        'direction' => 'out',
        'fingerprint' => hash('sha256', 'fingerprint-'.uniqid()),
    ], $overrides);
}

it('rejects two transactions with the same fingerprint', function () {
    Transaction::create(transactionAttributes(['fingerprint' => 'same']));
    Transaction::create(transactionAttributes(['fingerprint' => 'same']));
})->throws(QueryException::class, 'transactions_fingerprint_unique');

it('stores and reads back a 768-dim embedding', function () {
    $values = array_map(fn (int $i) => $i / 1000, range(0, 767));

    $created = Transaction::create(transactionAttributes(['embedding' => new Vector($values)]));
    $read = Transaction::find($created->id);

    expect($read->embedding)->toBeInstanceOf(Vector::class)
        ->and($read->embedding->toArray())->toHaveCount(768)
        ->and($read->embedding->toArray()[767])->toEqualWithDelta(0.767, 0.0001);
});

it('keeps amounts as integer cents', function () {
    $created = Transaction::create(transactionAttributes(['amount_cents' => 9_876_543_210]));

    expect(Transaction::find($created->id)->amount_cents)->toBe(9_876_543_210);
});

it('relates a transaction to its category', function () {
    $category = Category::create(['name' => 'Fornecedores', 'type' => 'expense', 'is_system' => true]);
    $transaction = Transaction::create(transactionAttributes([
        'category_id' => $category->id,
        'category_source' => 'rule',
        'confidence' => 0.95,
    ]));

    expect($transaction->fresh()->category->name)->toBe('Fornecedores')
        ->and($category->transactions)->toHaveCount(1)
        ->and($transaction->fresh()->confidence)->toBe('0.95');
});

it('rejects invalid enumerated and range values at the database', function (array $override) {
    Transaction::create(transactionAttributes($override));
})->throws(QueryException::class, 'check constraint')->with([
    'direction' => [['direction' => 'sideways']],
    'category_source' => [['category_source' => 'guess']],
    'confidence above 1' => [['confidence' => 1.5]],
    'confidence below 0' => [['confidence' => -0.1]],
]);

it('rejects an invalid category type at the database', function () {
    Category::create(['name' => 'Errada', 'type' => 'other', 'is_system' => false]);
})->throws(QueryException::class, 'check constraint');

it('rejects an invalid reconciliation method at the database', function () {
    $transaction = Transaction::create(transactionAttributes());
    $billId = DB::table('bills')->insertGetId([
        'counterparty' => 'Fornecedor Ficticio Ltda',
        'amount_cents' => 1250,
        'due_on' => '2026-11-10',
        'status' => 'open',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('reconciliations')->insert([
        'transaction_id' => $transaction->id,
        'bill_id' => $billId,
        'method' => 'magic',
        'score' => 1,
    ]);
})->throws(QueryException::class, 'check constraint');
