<?php

use App\Filament\Pages\Questions;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use App\Tools\SumByCategory;
use App\Tools\TopCounterparties;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;

beforeEach(fn () => $this->actingAs(User::factory()->create()));

it('serves the Perguntas page in the panel', function () {
    $this->get(Questions::getUrl())
        ->assertOk()
        ->assertSee('Perguntas')
        ->assertSee('Perguntar');
});

it('shows the answer, the source and the cited ids as links to the transactions', function () {
    importHistoryDataset();
    fakeOllamaChat([
        ollamaToolCall('sum_by_category', ['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte']),
        ollamaText('Você gastou com Transporte no período.'),
    ]);
    $ids = Transaction::whereRelation('category', 'name', 'Transporte')->pluck('id');
    $total = (new SumByCategory)->handle(['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte'])['formatted'];

    $page = Livewire::test(Questions::class)
        ->fillForm(['question' => 'Quanto gastei com transporte?'])
        ->call('ask')
        ->assertHasNoFormErrors()
        ->assertSee('Você gastou com Transporte no período.')
        ->assertSee('Fonte')
        ->assertSee('sum_by_category')
        ->assertSee("Transporte: $total")
        ->assertDontSee('Resposta sem fonte');

    foreach ($ids as $id) {
        $page->assertSeeHtml('href="'.e(TransactionResource::getUrl('view', ['record' => $id])).'"');
    }
});

it('formats the totals of each tool in the source block', function () {
    importHistoryDataset();
    fakeOllamaChat([
        ollamaToolCall('top_counterparties', ['from' => '2026-07-01', 'to' => '2026-12-31', 'direction' => 'out', 'limit' => 1]),
        ollamaToolCall('sum_by_category', ['from' => '2026-08-01', 'to' => '2026-08-31']),
        ollamaText('Pronto.'),
    ]);
    $top = (new TopCounterparties)->handle(['from' => '2026-07-01', 'to' => '2026-12-31', 'direction' => 'out', 'limit' => 1])['counterparties'][0];
    $august = (new SumByCategory)->handle(['from' => '2026-08-01', 'to' => '2026-08-31']);

    Livewire::test(Questions::class)
        ->fillForm(['question' => 'Quem mais recebeu e quanto gastei em agosto?'])
        ->call('ask')
        ->assertSee($top['counterparty'].': '.$top['formatted'])
        ->assertSee('Entradas: '.$august['money_in_formatted'])
        ->assertSee('Saídas: '.$august['money_out_formatted'])
        ->assertSee($august['categories'][0]['category'].': '.$august['categories'][0]['formatted']);
});

it('warns when the answer has no source', function () {
    Prism::fake([TextResponseFake::make()->withText('O saldo é R$ 1.000.000,00.')]);

    Livewire::test(Questions::class)
        ->fillForm(['question' => 'Qual o saldo?'])
        ->call('ask')
        ->assertSee('O saldo é R$ 1.000.000,00.')
        ->assertSee('Resposta sem fonte');
});

it('renders the model text escaped, never as HTML', function () {
    Prism::fake([TextResponseFake::make()->withText('<img src=x onerror=alert(1)> oi')]);

    Livewire::test(Questions::class)
        ->fillForm(['question' => 'Qual o saldo?'])
        ->call('ask')
        ->assertDontSeeHtml('<img src=x')
        ->assertSeeHtml('&lt;img src=x onerror=alert(1)&gt; oi');
});

it('shows a friendly notification when the model is unreachable', function () {
    Http::fake(['*/api/chat' => Http::response(['error' => 'down'], 500)]);

    Livewire::test(Questions::class)
        ->fillForm(['question' => 'Quanto gastei?'])
        ->call('ask')
        ->assertNotified(Notification::make()->danger()->title('Não foi possível responder agora.')->body('O modelo não respondeu. Verifique se o Ollama está no ar e tente de novo.'))
        ->assertDontSee('PrismException')
        ->assertDontSee('Fonte');
});

it('requires a question of at most 500 characters', function (string $question, string $rule) {
    $fake = Prism::fake();

    Livewire::test(Questions::class)
        ->fillForm(['question' => $question])
        ->call('ask')
        ->assertHasFormErrors(['question' => $rule]);

    $fake->assertCallCount(0);
})->with([
    'blank' => ['', 'required'],
    '501 characters' => [str_repeat('a', 501), 'max'],
]);

it('shows a cited transaction on its view page, escaped', function () {
    importHistoryDataset();
    $transaction = Transaction::first();
    $transaction->update(['description_raw' => '<b>PIX ENVIADO FULANO</b>']);

    $this->get(TransactionResource::getUrl('view', ['record' => $transaction]))
        ->assertOk()
        ->assertSee('<b>PIX ENVIADO FULANO</b>')
        ->assertDontSee('<b>PIX ENVIADO FULANO</b>', false)
        ->assertSee(Money::format($transaction->direction === 'out' ? -$transaction->amount_cents : $transaction->amount_cents));
});

it('warns about amounts in the answer that no tool returned', function () {
    importHistoryDataset();
    fakeOllamaChat([ollamaToolCall('list_transactions', ['limit' => 5]), ollamaText('O saldo é R$ 0,00 e o total R$1.234,57.')]);

    Livewire::test(Questions::class)
        ->fillForm(['question' => 'Qual o saldo?'])
        ->call('ask')
        ->assertSee('Valor não confere com a fonte: R$ 0,00, R$1.234,57')
        ->assertDontSee('Resposta sem fonte');
});

it('does not warn when every amount came from a tool', function () {
    importHistoryDataset();
    $total = (new SumByCategory)->handle(['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte'])['formatted'];
    fakeOllamaChat([
        ollamaToolCall('sum_by_category', ['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte']),
        ollamaText("Você gastou $total com Transporte."),
    ]);

    Livewire::test(Questions::class)
        ->fillForm(['question' => 'Quanto gastei com transporte?'])
        ->call('ask')
        ->assertSee("Você gastou $total com Transporte.")
        ->assertDontSee('Valor não confere com a fonte');
});

it('does not let the browser set the answer', function () {
    Livewire::test(Questions::class)
        ->set('answer', ['text' => 'forjado', 'has_source' => true, 'unverified_amounts' => [], 'sources' => [], 'links' => []]);
})->throws(CannotUpdateLockedPropertyException::class);

it('ties the Perguntar button to the ask request, so it is disabled while it runs', function () {
    Livewire::test(Questions::class)
        ->assertSeeHtml('wire:target="ask"')
        ->assertSeeHtml('wire:loading.attr="aria-disabled"');
});

// One locale per test: the panel keeps its navigation for the whole process, and each real request is a new one.
it('serves the Questions page in English when chosen', function () {
    $this->withSession(['locale' => 'en'])->get(Questions::getUrl())
        ->assertOk()
        ->assertSee('Questions')
        ->assertSee('Ask')
        ->assertDontSee('Perguntas')
        ->assertDontSee('Perguntar');
});

it('shows the answer frame and the source lines in English when chosen', function () {
    app()->setLocale('en');
    importHistoryDataset();
    fakeOllamaChat([
        ollamaToolCall('sum_by_category', ['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte']),
        ollamaToolCall('open_bills', []),
        ollamaText('R$ 1,00 in total.'),
    ]);
    $sum = (new SumByCategory)->handle(['from' => '2026-07-01', 'to' => '2026-12-31', 'category' => 'Transporte']);

    Livewire::test(Questions::class)
        ->fillForm(['question' => 'How much on transport?'])
        ->call('ask')
        ->assertSee('Answer')
        ->assertSee('Sources')
        ->assertSee('Sum by category')
        ->assertSee("Transporte: {$sum['formatted']} ({$sum['count']} transactions)")
        ->assertSee('0 open bills: R$ 0,00')
        ->assertSee('Amount does not match the source: R$ 1,00')
        ->assertDontSee('Fonte')
        ->assertDontSee('transações');
});

it('says in English that the model did not answer when chosen', function () {
    app()->setLocale('en');
    Http::fake(['*/api/chat' => Http::response(['error' => 'down'], 500)]);

    Livewire::test(Questions::class)
        ->fillForm(['question' => 'How much on transport?'])
        ->call('ask');

    Notification::assertNotified(Notification::make()->danger()->title('Could not answer right now.')->body('The model did not answer. Check that Ollama is up and try again.'));
});
