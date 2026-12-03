<?php

use App\Actions\CategorizeTransaction;
use App\Ai\Categorization;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Import;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
});

function makeTransaction(string $description): Transaction
{
    $import = Import::create(['file_name' => 'extrato.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Banco Falso 0001']);

    return Transaction::create([
        'import_id' => $import->id,
        'occurred_on' => '2026-07-01',
        'description_raw' => $description,
        'description_normalized' => Transaction::normalizeDescription($description),
        'amount_cents' => 12345,
        'direction' => 'out',
        'fingerprint' => bin2hex(random_bytes(32)),
    ]);
}

function makeRule(string $pattern, string $category): CategoryRule
{
    return CategoryRule::create(['pattern' => $pattern, 'category_id' => Category::where('name', $category)->value('id')]);
}

it('categorizes by a matching rule without ever calling the LLM', function () {
    $categorizer = fakeCategorizer();
    $rule = makeRule('enel', 'Energia');
    $transaction = makeTransaction('PAG BOLETO ENEL SP');

    app(CategorizeTransaction::class)->handle($transaction);

    $transaction->refresh();
    expect($categorizer->calls)->toBe([])
        ->and($transaction->category->name)->toBe('Energia')
        ->and($transaction->category_source)->toBe('rule')
        ->and($transaction->confidence)->toBe('1.00')
        ->and($transaction->reason)->toBe("Rule #{$rule->id}");
});

it('calls the LLM exactly once when no rule matches', function () {
    $categorizer = fakeCategorizer([new Categorization('Telecom', 0.82, 'phone carrier')]);
    makeRule('enel', 'Energia');
    $transaction = makeTransaction('PAG BOLETO VIVO FIXO');

    app(CategorizeTransaction::class)->handle($transaction);

    $transaction->refresh();
    expect($categorizer->calls)->toHaveCount(1)
        ->and($categorizer->calls[0]['description'])->toBe('PAG BOLETO VIVO FIXO')
        ->and($categorizer->calls[0]['categories'])->toEqualCanonicalizing(Category::pluck('name')->all())
        ->and($categorizer->calls[0]['examples'])->toBe([])
        ->and($transaction->category->name)->toBe('Telecom')
        ->and($transaction->category_source)->toBe('llm')
        ->and($transaction->confidence)->toBe('0.82')
        ->and($transaction->reason)->toBe('phone carrier');
});

it('lets the longest matching pattern win', function () {
    fakeCategorizer();
    makeRule('pag boleto', 'Fornecedores');
    $longest = makeRule('pag boleto enel', 'Energia');
    makeRule('enel', 'Outras despesas');

    $transaction = makeTransaction('PAG BOLETO ENEL SP');
    app(CategorizeTransaction::class)->handle($transaction);

    expect($transaction->fresh()->reason)->toBe("Rule #{$longest->id}")
        ->and($transaction->fresh()->category->name)->toBe('Energia');
});

it('breaks a tie between equally long patterns by the lowest rule id', function () {
    fakeCategorizer();
    $first = makeRule('enel', 'Energia');
    makeRule('g en', 'Fornecedores');

    $transaction = makeTransaction('PAG ENEL');
    app(CategorizeTransaction::class)->handle($transaction);

    expect($transaction->fresh()->reason)->toBe("Rule #{$first->id}");
});

it('ignores case and accents on both sides', function (string $pattern, string $description) {
    $categorizer = fakeCategorizer();
    makeRule($pattern, 'Energia');

    $transaction = makeTransaction($description);
    app(CategorizeTransaction::class)->handle($transaction);

    expect($categorizer->calls)->toBe([])
        ->and($transaction->fresh()->category_source)->toBe('rule');
})->with([
    ['Enel', 'PAG BOLETO ENEL'],
    ['ENÉL', 'pag boleto enel'],
    ['enel', 'Pag Boleto Enél'],
]);

it('treats % and _ in a pattern literally', function (string $description, bool $matches) {
    $categorizer = fakeCategorizer([new Categorization('Outras despesas', 0.5, 'unknown')]);
    makeRule('50%_off', 'Alimentação');

    $transaction = makeTransaction($description);
    app(CategorizeTransaction::class)->handle($transaction);

    expect($transaction->fresh()->category_source)->toBe($matches ? 'rule' : 'llm')
        ->and($categorizer->calls)->toHaveCount($matches ? 0 : 1);
})->with([
    'literal text' => ['IFOOD 50%_OFF', true],
    '% as wildcard' => ['IFOOD 50 ANY_OFF', false],
    '_ as wildcard' => ['IFOOD 50%XOFF', false],
]);

it('does not match a rule whose pattern is only partly in the description', function () {
    $categorizer = fakeCategorizer([new Categorization('Energia', 0.9, 'bill')]);
    makeRule('enel sp', 'Energia');

    app(CategorizeTransaction::class)->handle(makeTransaction('PAG ENEL RJ'));

    expect($categorizer->calls)->toHaveCount(1);
});
