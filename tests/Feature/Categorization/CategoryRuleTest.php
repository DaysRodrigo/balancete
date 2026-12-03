<?php

use App\Actions\ImportStatement;
use App\Models\Category;
use App\Models\CategoryRule;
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
