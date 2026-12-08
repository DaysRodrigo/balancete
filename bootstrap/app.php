<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The default message carries the bound values and Postgres' DETAIL (statement
        // text, amounts, CPFs). Log only what locates the failure.
        $exceptions->report(function (QueryException $e) {
            Log::error('Database query failed.', [
                'connection' => $e->connectionName,
                'sqlstate' => (string) ($e->errorInfo[0] ?? $e->getCode()),
                'sql' => $e->getSql(),
            ]);
        })->stop();
    })->create();
