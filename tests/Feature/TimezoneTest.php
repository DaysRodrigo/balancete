<?php

use Illuminate\Support\Carbon;

it('uses the Brazilian local time, so "today" matches the user\'s calendar', function () {
    expect(config('app.timezone'))->toBe('America/Sao_Paulo');

    // 01:00 UTC on Dec 4 is still Dec 3 in São Paulo.
    Carbon::setTestNow(Carbon::parse('2026-12-04T01:00:00Z'));

    expect(now()->toDateString())->toBe('2026-12-03');
});
