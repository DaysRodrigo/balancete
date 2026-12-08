<?php

use App\Filament\Resources\CategoryRules\CategoryRuleResource;
use App\Filament\Resources\CategoryRules\Pages\ListCategoryRules;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Import;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    $this->actingAs(User::factory()->create());
});

function ruleFor(string $pattern, string $category): CategoryRule
{
    return CategoryRule::create(['pattern' => $pattern, 'category_id' => Category::where('name', $category)->value('id')]);
}

it('redirects a guest to the login page', function () {
    auth()->logout();

    $this->get('/admin/category-rules')->assertRedirect('/admin/login');
});

it('lists the rules with pattern, category and creation date, under Regras', function () {
    $rule = ruleFor('posto ipiranga', 'Transporte');
    $rule->forceFill(['created_at' => '2026-12-05 10:00:00'])->save();

    $this->get('/admin/category-rules')->assertOk()->assertSee('Regras');
    Livewire::test(ListCategoryRules::class)
        ->assertCanSeeTableRecords([$rule])
        ->assertSee('posto ipiranga')
        ->assertSee('Transporte')
        ->assertSee('05/12/2026');
});

it('searches the rules by pattern', function () {
    $fuel = ruleFor('posto ipiranga', 'Transporte');
    $power = ruleFor('enel', 'Energia');

    Livewire::test(ListCategoryRules::class)
        ->searchTable('ipiranga')
        ->assertCanSeeTableRecords([$fuel])
        ->assertCanNotSeeTableRecords([$power]);
});

it('deletes a rule and leaves the transactions it labeled as they are', function () {
    $rule = ruleFor('posto ipiranga', 'Transporte');
    $import = Import::create(['file_name' => 'x.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Banco Falso 0001']);
    $labeled = Transaction::create([
        'import_id' => $import->id, 'occurred_on' => '2026-07-15', 'description_raw' => 'POSTO IPIRANGA',
        'description_normalized' => 'posto ipiranga', 'amount_cents' => 1000, 'direction' => 'out',
        'fingerprint' => bin2hex(random_bytes(32)), 'category_id' => $rule->category_id,
        'category_source' => 'rule', 'confidence' => 1, 'reason' => "Rule #{$rule->id}",
    ]);

    Livewire::test(ListCategoryRules::class)
        ->callAction(TestAction::make('delete')->table($rule))
        ->assertHasNoActionErrors();

    expect(CategoryRule::count())->toBe(0)
        ->and($labeled->fresh()->only(['category_id', 'category_source']))->toBe(['category_id' => $rule->category_id, 'category_source' => 'rule']);
});

it('has no create or edit: a rule is created from a transaction and changed by deleting it', function () {
    expect(array_keys(CategoryRuleResource::getPages()))->toBe(['index'])
        ->and(CategoryRuleResource::canCreate())->toBeFalse();
});

// One locale per test: the panel keeps its navigation for the whole process, and each real request is a new one.
it('shows the rules screen in pt-BR by default', function () {
    ruleFor('vivo fixo', 'Telecom');

    $this->get('/admin/category-rules')->assertOk()
        ->assertSee('Regras')->assertSee('Padrão')->assertSee('Criada em');
});

it('shows the rules screen in English when chosen', function () {
    ruleFor('vivo fixo', 'Telecom');

    $this->withSession(['locale' => 'en'])->get('/admin/category-rules')->assertOk()
        ->assertSee('Rules')->assertSee('Pattern')->assertSee('Created at')
        ->assertDontSee('Regras')->assertDontSee('Criada em');
});

it('explains in English that deleting keeps the labels', function () {
    app()->setLocale('en');
    $rule = ruleFor('vivo fixo', 'Telecom');

    $page = Livewire::test(ListCategoryRules::class)->mountAction(TestAction::make('delete')->table($rule));

    expect($page->instance()->getMountedAction()->getModalDescription())
        ->toBe('The transactions this rule already labeled keep their category; only the next imports stop using it.');
});
