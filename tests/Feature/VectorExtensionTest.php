<?php

use Illuminate\Support\Facades\DB;

it('runs the test suite against the postgres testing database', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('balancete_testing');
});

it('has the pgvector extension enabled by migration', function () {
    $installed = DB::table('pg_extension')->where('extname', 'vector')->exists();

    expect($installed)->toBeTrue();
});
