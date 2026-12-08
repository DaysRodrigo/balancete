<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

it('logs a failed query without bound values or the database detail', function () {
    Log::spy();

    $previous = new PDOException('SQLSTATE[23505]: Unique violation: DETAIL: Key (fingerprint)=(PIX 803.802.851-19 ELAINE) already exists.');
    $previous->errorInfo = ['23505', 7, 'duplicate key'];

    report(new QueryException('pgsql', 'insert into transactions (description_raw, amount_cents) values (?, ?)', ['PIX 803.802.851-19 ELAINE', 123456], $previous));

    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) {
        $logged = $message.json_encode($context);

        expect($logged)->not->toContain('803.802.851-19')
            ->not->toContain('ELAINE')
            ->not->toContain('123456')
            ->and($context)->toBe([
                'connection' => 'pgsql',
                'sqlstate' => '23505',
                'sql' => 'insert into transactions (description_raw, amount_cents) values (?, ?)',
            ]);

        return true;
    });
});
