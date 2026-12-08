<?php

use App\Actions\ImportStatement;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Import;
use App\Models\Transaction;
use Illuminate\Support\Facades\Storage;

it('stores the pattern with the same normalization as the transaction description', function () {
    $category = Category::create(['name' => 'Energia', 'type' => 'expense']);

    $rule = CategoryRule::create(['pattern' => "  ENÉL   Distribuição \t", 'category_id' => $category->id]);

    expect($rule->pattern)->toBe('enel distribuicao')
        ->and($rule->fresh()->pattern)->toBe('enel distribuicao');
});

it('shares one normalization between the import and the rules', function (string $text) {
    $category = Category::create(['name' => 'Energia', 'type' => 'expense']);
    $rule = CategoryRule::create(['pattern' => $text, 'category_id' => $category->id]);

    expect(Transaction::normalizeDescription($text))->toBe($rule->pattern);
})->with([
    'accents and case' => ['PAG BOLETO ENÉL São Paulo'],
    'extra spaces' => ["  TARIFA   PACOTE\tSERVIÇOS  "],
    'symbols' => ['UBER *TRIP 50%_OFF'],
]);

it('normalizes the imported description exactly like a rule pattern', function () {
    Storage::fake('local');
    $category = Category::create(['name' => 'Energia', 'type' => 'expense']);
    $text = '  PAG BOLETO   ENÉL São Paulo ';

    app(ImportStatement::class)->handle(tempCsv(STATEMENT_HEADER."01/07/2026;{$text};-10,00;Energia\n"), 'Banco Falso 0001');
    $rule = CategoryRule::create(['pattern' => $text, 'category_id' => $category->id]);

    expect(Transaction::sole()->description_normalized)->toBe($rule->pattern);
});

it('rejects a pattern shorter than 3 normalized characters', function (string $pattern) {
    $category = Category::create(['name' => 'Energia', 'type' => 'expense']);

    CategoryRule::create(['pattern' => $pattern, 'category_id' => $category->id]);
})->with(['', '  ', 'ab', ' É  ', "É\t"])->throws(InvalidArgumentException::class);

it('accepts a pattern with exactly 3 normalized characters', function () {
    $category = Category::create(['name' => 'Energia', 'type' => 'expense']);

    expect(CategoryRule::create(['pattern' => ' Ó i ', 'category_id' => $category->id])->pattern)->toBe('o i');
});

it('labels the existing LLM and uncategorized matches when applied, never user or rule labels', function () {
    $fuel = Category::create(['name' => 'Combustível', 'type' => 'expense']);
    $other = Category::create(['name' => 'Outras despesas', 'type' => 'expense']);
    $import = Import::create(['file_name' => 'x.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Banco Falso 0001']);
    $make = fn (string $description, array $label = []) => Transaction::create([
        'import_id' => $import->id, 'occurred_on' => '2026-07-15', 'description_raw' => $description,
        'description_normalized' => Transaction::normalizeDescription($description), 'amount_cents' => 1000,
        'direction' => 'out', 'fingerprint' => bin2hex(random_bytes(32)), ...$label,
    ]);

    $llm = $make('COMPRA POSTO IPIRANGA 123', ['category_id' => $other->id, 'category_source' => 'llm', 'confidence' => 0.6, 'reason' => 'guess']);
    $none = $make('COMPRA Posto  Ipiranga');
    $user = $make('COMPRA POSTO IPIRANGA 9', ['category_id' => $other->id, 'category_source' => 'user', 'confidence' => 1, 'reason' => Transaction::REASON_CORRECTED]);
    $byRule = $make('POSTO IPIRANGA LOJA', ['category_id' => $other->id, 'category_source' => 'rule', 'confidence' => 1, 'reason' => 'Rule #99']);
    $unrelated = $make('PAG BOLETO ENEL', ['category_id' => $other->id, 'category_source' => 'llm', 'confidence' => 0.6, 'reason' => 'guess']);

    $rule = CategoryRule::create(['pattern' => 'posto ipiranga', 'category_id' => $fuel->id]);

    expect($rule->applyToExisting())->toBe(2);

    foreach ([$llm, $none] as $t) {
        expect($t->fresh()->only(['category_id', 'category_source', 'confidence', 'reason']))
            ->toBe(['category_id' => $fuel->id, 'category_source' => 'rule', 'confidence' => '1.00', 'reason' => "Rule #{$rule->id}"]);
    }
    foreach ([$user, $byRule, $unrelated] as $t) {
        expect($t->fresh()->category_id)->toBe($other->id)
            ->and($t->fresh()->category_source)->toBe($t->category_source);
    }
});

it('matches % and _ in a pattern literally when applied', function () {
    $category = Category::create(['name' => 'Outras despesas', 'type' => 'expense']);
    $import = Import::create(['file_name' => 'x.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Banco Falso 0001']);
    Transaction::create([
        'import_id' => $import->id, 'occurred_on' => '2026-07-15', 'description_raw' => 'UBER TRIP',
        'description_normalized' => 'uber trip', 'amount_cents' => 1000, 'direction' => 'out', 'fingerprint' => bin2hex(random_bytes(32)),
    ]);

    expect(CategoryRule::create(['pattern' => 'uber%', 'category_id' => $category->id])->applyToExisting())->toBe(0);
});
