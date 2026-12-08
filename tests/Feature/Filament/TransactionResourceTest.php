<?php

use App\Actions\CategorizeTransaction;
use App\Ai\Categorization;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\Pages\ViewTransaction;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Import;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    $this->actingAs(User::factory()->create());
    $this->embedder = fakeEmbedder();
    $this->import = Import::create(['file_name' => 'extrato.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Banco Falso 0001']);
});

function categoryId(string $name): int
{
    return Category::where('name', $name)->value('id');
}

/** @param array<string, mixed> $overrides */
function panelTransaction(Import $import, string $description, array $overrides = []): Transaction
{
    return Transaction::create([
        'import_id' => $import->id,
        'occurred_on' => '2026-07-15',
        'description_raw' => $description,
        'description_normalized' => Transaction::normalizeDescription($description),
        'amount_cents' => 123456,
        'direction' => 'out',
        'fingerprint' => bin2hex(random_bytes(32)),
        'embedding' => fakeEmbedder()->embed($description),
        ...$overrides,
    ]);
}

it('lists exactly the review queue on the Revisar tab', function () {
    $uncategorized = panelTransaction($this->import, 'PIX ENVIADO FULANO FICTICIO');
    $unsure = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.4]);
    $sure = panelTransaction($this->import, 'PAG BOLETO VIVO FIXO', ['category_id' => categoryId('Telecom'), 'category_source' => 'llm', 'confidence' => 0.9]);
    $byRule = panelTransaction($this->import, 'PAG BOLETO ENEL SP', ['category_id' => categoryId('Energia'), 'category_source' => 'rule', 'confidence' => 1]);

    Livewire::test(ListTransactions::class)
        ->set('activeTab', 'review')
        ->assertCanSeeTableRecords([$uncategorized, $unsure])
        ->assertCanNotSeeTableRecords([$sure, $byRule])
        ->assertCountTableRecords(Transaction::needsReview()->count())
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$uncategorized, $unsure, $sure, $byRule]);
});

it('opens on the Revisar tab', function () {
    Livewire::test(ListTransactions::class)->assertSet('activeTab', 'review');
});

it('formats the date, the amount from cents with the direction sign, the source and the confidence', function () {
    panelTransaction($this->import, 'PAG BOLETO VIVO FIXO', ['category_id' => categoryId('Telecom'), 'category_source' => 'llm', 'confidence' => 0.65]);
    panelTransaction($this->import, 'PIX RECEBIDO CLIENTE FICTICIO', ['direction' => 'in', 'amount_cents' => 5, 'occurred_on' => '2026-07-02']);

    Livewire::test(ListTransactions::class)
        ->set('activeTab', 'all')
        ->assertSee('15/07/2026')
        ->assertSee('-R$ 1.234,56')
        ->assertSee('R$ 0,05')
        ->assertDontSee('-R$ 0,05')
        ->assertSee('Telecom')
        ->assertSee('LLM')
        ->assertSee('0,65');
});

it('filters by category and by source', function () {
    $telecom = panelTransaction($this->import, 'PAG BOLETO VIVO FIXO', ['category_id' => categoryId('Telecom'), 'category_source' => 'llm', 'confidence' => 0.9]);
    $energy = panelTransaction($this->import, 'PAG BOLETO ENEL SP', ['category_id' => categoryId('Energia'), 'category_source' => 'rule', 'confidence' => 1]);

    Livewire::test(ListTransactions::class)
        ->set('activeTab', 'all')
        ->filterTable('category_id', categoryId('Telecom'))
        ->assertCanSeeTableRecords([$telecom])
        ->assertCanNotSeeTableRecords([$energy])
        ->resetTableFilters()
        ->filterTable('category_source', 'rule')
        ->assertCanSeeTableRecords([$energy])
        ->assertCanNotSeeTableRecords([$telecom]);
});

it('confirms the current category as a user label', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.4, 'reason' => 'looks like a supplier']);

    Livewire::test(ListTransactions::class)
        ->callAction(TestAction::make('confirm')->table($transaction))
        ->assertHasNoActionErrors();

    $transaction->refresh();
    expect($transaction->category_id)->toBe(categoryId('Fornecedores'))
        ->and($transaction->category_source)->toBe('user')
        ->and($transaction->confidence)->toBe('1.00')
        ->and($transaction->reason)->toBe(Transaction::REASON_CONFIRMED)
        ->and(Transaction::needsReview()->count())->toBe(0);
});

it('disables Confirmar when there is no category', function () {
    $transaction = panelTransaction($this->import, 'PIX ENVIADO FULANO FICTICIO');

    Livewire::test(ListTransactions::class)
        ->assertActionDisabled(TestAction::make('confirm')->table($transaction));
});

it('shows Confirmar only when the label did not come from the user', function (string $source, bool $visible) {
    $transaction = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => $source, 'confidence' => 1]);

    $page = Livewire::test(ListTransactions::class)->set('activeTab', 'all');
    $visible
        ? $page->assertActionVisible(TestAction::make('confirm')->table($transaction))
        : $page->assertActionHidden(TestAction::make('confirm')->table($transaction));
})->with([
    'llm' => ['llm', true],
    'rule' => ['rule', true],
    'user' => ['user', false],
]);

it('corrects to any category, even one of the other direction', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.4]);

    Livewire::test(ListTransactions::class)
        ->callAction(TestAction::make('correct')->table($transaction), data: ['category_id' => categoryId('Outras receitas')])
        ->assertHasNoActionErrors();

    $transaction->refresh();
    expect($transaction->category_id)->toBe(categoryId('Outras receitas'))
        ->and($transaction->category_source)->toBe('user')
        ->and($transaction->confidence)->toBe('1.00')
        ->and($transaction->reason)->toBe(Transaction::REASON_CORRECTED);
});

it('requires an existing category to correct', function () {
    $transaction = panelTransaction($this->import, 'PIX ENVIADO FULANO FICTICIO');

    Livewire::test(ListTransactions::class)
        ->callAction(TestAction::make('correct')->table($transaction), data: ['category_id' => 999999])
        ->assertHasActionErrors(['category_id']);

    expect($transaction->fresh()->category_source)->toBeNull();
});

it('turns a correction into an example for the next similar transaction', function () {
    $corrected = panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA', ['category_id' => categoryId('Outras despesas'), 'category_source' => 'llm', 'confidence' => 0.3]);
    $categorizer = fakeCategorizer([
        new Categorization('Outras despesas', 0.9, 'guess'),
        new Categorization('Fornecedores', 0.9, 'like the example'),
    ]);

    // Before the correction the LLM guess is not an example (it never learns from itself).
    app(CategorizeTransaction::class)->handle(panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA'));
    expect($categorizer->calls[0]['examples'])->toBe([]);

    Livewire::test(ListTransactions::class)
        ->callAction(TestAction::make('correct')->table($corrected), data: ['category_id' => categoryId('Fornecedores')]);

    app(CategorizeTransaction::class)->handle(panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA'));
    expect($categorizer->calls[1]['examples'])->toContain(['description' => 'PAG BOLETO PAPELARIA FICTICIA', 'category' => 'Fornecedores']);
});

it('suggests a rule on the third identical label, not on the second', function () {
    $transactions = collect(range(1, 3))->map(fn () => panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA', ['category_id' => categoryId('Outras despesas'), 'category_source' => 'llm', 'confidence' => 0.3]));

    $page = Livewire::test(ListTransactions::class);

    $page->callAction(TestAction::make('correct')->table($transactions[0]), data: ['category_id' => categoryId('Fornecedores')]);
    $page->callAction(TestAction::make('correct')->table($transactions[1]), data: ['category_id' => categoryId('Fornecedores')]);
    Notification::assertNotNotified('Criar regra?');

    $page->callAction(TestAction::make('correct')->table($transactions[2]), data: ['category_id' => categoryId('Fornecedores')]);
    Notification::assertNotified('Criar regra?');
});

it('suggests a rule on the third confirmation too', function () {
    $transactions = collect(range(1, 3))->map(fn () => panelTransaction($this->import, 'TARIFA PACOTE SERVICOS', ['category_id' => categoryId('Tarifas bancárias'), 'category_source' => 'llm', 'confidence' => 0.5]));

    $page = Livewire::test(ListTransactions::class);
    foreach ($transactions as $transaction) {
        $page->callAction(TestAction::make('confirm')->table($transaction));
    }

    Notification::assertNotified('Criar regra?');
});

it('does not suggest a rule when one already covers the description', function () {
    CategoryRule::create(['pattern' => 'papelaria', 'category_id' => categoryId('Fornecedores')]);
    $transactions = collect(range(1, 3))->map(fn () => panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.3]));

    $page = Livewire::test(ListTransactions::class);
    foreach ($transactions as $transaction) {
        $page->callAction(TestAction::make('confirm')->table($transaction));
    }

    Notification::assertNotNotified('Criar regra?');
});

it('opens the Criar regra form from the suggestion link', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'user', 'confidence' => 1]);

    Livewire::withQueryParams(['tab' => 'all', 'tableAction' => 'createRule', 'tableActionRecord' => $transaction->getKey()])
        ->test(ListTransactions::class)
        ->call('mountDefaultActions') // the browser does this on wire:init
        ->assertSet('mountedActions.0.name', 'createRule')
        ->assertSet('mountedActions.0.context.recordKey', $transaction->getKey())
        ->assertActionDataSet(['pattern' => 'pag boleto papelaria ficticia']);
});

it('creates a rule with a pre-filled, editable, normalized pattern', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'user', 'confidence' => 1]);

    Livewire::test(ListTransactions::class)
        ->set('activeTab', 'all')
        ->mountAction(TestAction::make('createRule')->table($transaction))
        ->assertActionDataSet(['pattern' => 'pag boleto papelaria ficticia', 'category_id' => categoryId('Fornecedores')])
        ->setActionData(['pattern' => '  Papelaria   FICTÍCIA '])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $rule = CategoryRule::sole();
    expect($rule->pattern)->toBe('papelaria ficticia')
        ->and($rule->category_id)->toBe(categoryId('Fornecedores'));
});

it('rejects a rule pattern shorter than 3 characters after normalization', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'user', 'confidence' => 1]);

    Livewire::test(ListTransactions::class)
        ->set('activeTab', 'all')
        ->callAction(TestAction::make('createRule')->table($transaction), data: ['pattern' => '  Áb  ', 'category_id' => categoryId('Fornecedores')])
        ->assertHasActionErrors(['pattern']);

    expect(CategoryRule::count())->toBe(0);
});

it('renders a malicious description and reason escaped, never as HTML', function () {
    panelTransaction($this->import, '<script>alert(1)</script> PIX', [
        'category_id' => categoryId('Outras despesas'), 'category_source' => 'llm', 'confidence' => 0.2,
        'reason' => '<img src=x onerror=alert(2)>',
    ]);

    Livewire::test(ListTransactions::class)
        ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertSeeHtml('&lt;img src=x onerror=alert(2)&gt;')
        ->assertDontSeeHtml('<img src=x onerror=alert(2)>');
});

it('shows the confidence and the account in the detail', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.4]);

    Livewire::test(ViewTransaction::class, ['record' => $transaction->id])
        ->assertSee('Confiança')
        ->assertSee('0,40')
        ->assertSee('Conta')
        ->assertSee('Banco Falso 0001');
});

it('confirms and corrects from the detail, like the list', function () {
    $confirmed = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.4]);
    $corrected = panelTransaction($this->import, 'PAG BOLETO OUTRO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.4]);

    Livewire::test(ViewTransaction::class, ['record' => $confirmed->id])
        ->callAction('confirm')
        ->assertHasNoActionErrors();
    Livewire::test(ViewTransaction::class, ['record' => $corrected->id])
        ->callAction('correct', data: ['category_id' => categoryId('Outras despesas')])
        ->assertHasNoActionErrors();

    expect($confirmed->fresh()->only(['category_source', 'reason']))->toBe(['category_source' => 'user', 'reason' => Transaction::REASON_CONFIRMED])
        ->and($corrected->fresh()->only(['category_id', 'category_source', 'reason']))->toBe(['category_id' => categoryId('Outras despesas'), 'category_source' => 'user', 'reason' => Transaction::REASON_CORRECTED]);
});

it('hides Confirmar in the detail of a user label', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'user', 'confidence' => 1]);

    Livewire::test(ViewTransaction::class, ['record' => $transaction->id])
        ->assertActionHidden('confirm')
        ->assertActionVisible('correct');
});

it('applies a new rule to the existing matches and says how many changed', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA', ['category_id' => categoryId('Outras despesas'), 'category_source' => 'llm', 'confidence' => 0.3]);
    $other = panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA 2', ['category_id' => categoryId('Outras despesas'), 'category_source' => 'llm', 'confidence' => 0.3]);

    Livewire::test(ListTransactions::class)
        ->set('activeTab', 'all')
        ->callAction(TestAction::make('createRule')->table($transaction), data: ['pattern' => 'papelaria ficticia', 'category_id' => categoryId('Fornecedores')])
        ->assertHasNoActionErrors();

    Notification::assertNotified(Notification::make()->title('Regra criada')->body('2 transações atualizadas.')->success());
    expect($other->fresh()->category_source)->toBe('rule');
});

it('labels the rule modal submit button Criar regra', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO PAPELARIA FICTICIA', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'user', 'confidence' => 1]);

    $page = Livewire::test(ListTransactions::class)->set('activeTab', 'all')->mountAction(TestAction::make('createRule')->table($transaction));

    expect($page->instance()->getMountedAction()->getModalSubmitActionLabel())->toBe('Criar regra');
});

it('labels the id as ID in the detail', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO');

    $html = Livewire::test(ViewTransaction::class, ['record' => $transaction->id])->html();

    expect($html)->toMatch('/>\s*ID\s*</')->not->toMatch('/>\s*Id\s*</');
});

// One locale per test: the panel keeps its navigation for the whole process, and each real request is a new one.
it('shows the screen and the fixed reasons in pt-BR by default', function () {
    $rule = CategoryRule::create(['pattern' => 'vivo fixo', 'category_id' => categoryId('Telecom')]);
    panelTransaction($this->import, 'PAG BOLETO VIVO FIXO', ['category_id' => categoryId('Telecom'), 'category_source' => 'rule', 'confidence' => 1, 'reason' => "Rule #{$rule->id}"]);
    panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'user', 'confidence' => 1, 'reason' => Transaction::REASON_CONFIRMED]);

    $this->get('/admin/transactions?tab=all')->assertOk()
        ->assertSee('Transações')->assertSee('Revisar')->assertSee('Descrição')->assertSee('Usuário')
        ->assertSee("Regra #{$rule->id}")->assertSee('Confirmado pelo usuário');
});

it('shows the screen and the fixed reasons in English when chosen', function () {
    $rule = CategoryRule::create(['pattern' => 'vivo fixo', 'category_id' => categoryId('Telecom')]);
    panelTransaction($this->import, 'PAG BOLETO VIVO FIXO', ['category_id' => categoryId('Telecom'), 'category_source' => 'rule', 'confidence' => 1, 'reason' => "Rule #{$rule->id}"]);
    panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'user', 'confidence' => 1, 'reason' => Transaction::REASON_CONFIRMED]);

    $this->withSession(['locale' => 'en'])->get('/admin/transactions?tab=all')->assertOk()
        ->assertSee('Transactions')->assertSee('Review')->assertSee('Description')->assertSee('User')
        ->assertSee("Rule #{$rule->id}")->assertSee('Confirmed by the user')
        ->assertDontSee('Transações')->assertDontSee('Descrição')->assertDontSee('Confirmado pelo usuário');
});

it('never translates the reason the LLM wrote, even when it looks like a fixed one', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO OUTRO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.9, 'reason' => 'Confirmed by the user']);

    expect($transaction->displayReason())->toBe('Confirmed by the user');
});

it('labels the correct modal submit button after its action', function () {
    $transaction = panelTransaction($this->import, 'PAG BOLETO DUVIDOSO', ['category_id' => categoryId('Fornecedores'), 'category_source' => 'llm', 'confidence' => 0.4]);

    $page = Livewire::test(ListTransactions::class)->mountAction(TestAction::make('correct')->table($transaction));

    expect($page->instance()->getMountedAction()->getModalSubmitActionLabel())->toBe('Corrigir');
});
