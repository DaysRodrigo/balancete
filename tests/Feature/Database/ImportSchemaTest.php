<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function insertImport(array $overrides = []): int
{
    return DB::table('imports')->insertGetId(array_merge([
        'file_name' => 'extrato.csv',
        'file_hash' => hash('sha256', 'extrato'),
        'account' => 'Banco Falso 0001',
    ], $overrides));
}

it('defaults the import status to pending', function () {
    $id = insertImport();

    expect(DB::table('imports')->where('id', $id)->value('status'))->toBe('pending');
});

it('accepts every known import status', function (string $status) {
    expect(insertImport(['status' => $status]))->toBeInt();
})->with(['pending', 'processing', 'done', 'failed']);

it('rejects an unknown import status at the database', function () {
    insertImport(['status' => 'finished']);
})->throws(QueryException::class, 'check constraint');
