<?php

use App\Models\Transaction;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;

it('prints the answer, the tools called with their arguments and the cited ids', function () {
    importHistoryDataset();
    fakeOllamaChat([
        ollamaToolCall('sum_by_category', ['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte']),
        ollamaText('Você gastou com Transporte no período.'),
    ]);
    $ids = Transaction::whereRelation('category', 'name', 'Transporte')
        ->orderByDesc('occurred_on')->orderByDesc('id')->pluck('id')->implode(', ');

    $this->artisan('balancete:ask', ['question' => 'Quanto gastei com transporte?'])
        ->expectsOutputToContain('Você gastou com Transporte no período.')
        ->expectsOutputToContain('sum_by_category {"from":"2026-07-01","to":"2026-12-31","category":"Transporte"}')
        ->expectsOutputToContain("Transaction ids: $ids")
        ->assertSuccessful();
});

it('flags an answer without source', function () {
    Prism::fake([TextResponseFake::make()->withText('O saldo é R$ 1.000.000,00.')]);

    $this->artisan('balancete:ask', ['question' => 'Qual o saldo?'])
        ->expectsOutputToContain('O saldo é R$ 1.000.000,00.')
        ->expectsOutputToContain('Tools: none')
        ->expectsOutputToContain('No source: no tool returned data.')
        ->assertSuccessful();
});

it('fails on a question longer than 500 characters', function () {
    $fake = Prism::fake();

    $this->artisan('balancete:ask', ['question' => str_repeat('a', 501)])
        ->expectsOutputToContain('500')
        ->assertFailed();

    $fake->assertCallCount(0);
});

it('fails with the error class when the model cannot be reached', function () {
    Http::fake(['*/api/chat' => Http::response(['error' => 'down'], 500)]);

    $this->artisan('balancete:ask', ['question' => 'Quanto gastei?'])
        ->expectsOutputToContain('Could not answer: PrismException')
        ->assertFailed();
});

it('flags amounts that no tool returned', function () {
    Prism::fake([TextResponseFake::make()->withText('O saldo é R$ 1.000.000,00.')]);

    $this->artisan('balancete:ask', ['question' => 'Qual o saldo?'])
        ->expectsOutputToContain('Amount not in source: R$ 1.000.000,00')
        ->assertSuccessful();
});
