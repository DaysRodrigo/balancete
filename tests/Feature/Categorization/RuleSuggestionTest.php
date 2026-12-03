<?php

use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Import;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    $this->import = Import::create(['file_name' => 'extrato.csv', 'file_hash' => bin2hex(random_bytes(32)), 'account' => 'Banco Falso 0001']);
});

function suggestionCandidate(Import $import, string $description, string $category, ?string $source = 'user'): Transaction
{
    return Transaction::create([
        'import_id' => $import->id,
        'occurred_on' => '2026-07-01',
        'description_raw' => $description,
        'description_normalized' => Transaction::normalizeDescription($description),
        'amount_cents' => 4990,
        'direction' => 'out',
        'fingerprint' => bin2hex(random_bytes(32)),
        'category_id' => Category::where('name', $category)->value('id'),
        'category_source' => $source,
        'confidence' => 1,
    ]);
}

it('suggests a rule from the third identical user label on', function () {
    $first = suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');
    expect(CategoryRule::shouldSuggestFor($first))->toBeFalse();

    $second = suggestionCandidate($this->import, 'pag  boleto papelaria ficticia', 'Fornecedores');
    expect(CategoryRule::shouldSuggestFor($second))->toBeFalse();

    $third = suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');
    expect(CategoryRule::shouldSuggestFor($third))->toBeTrue();
});

it('only counts user labels with the same normalized description and category', function () {
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores', 'llm');
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Outras despesas');
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA OUTRA', 'Fornecedores');
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');
    $last = suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');

    expect(CategoryRule::shouldSuggestFor($last))->toBeFalse();
});

it('does not suggest a rule when one already covers the description', function () {
    CategoryRule::create(['pattern' => 'papelaria', 'category_id' => Category::where('name', 'Aluguel')->value('id')]);
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');
    $third = suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');

    expect(CategoryRule::shouldSuggestFor($third))->toBeFalse();
});

it('never suggests for a transaction that is not a user label', function () {
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');
    suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores');
    $guess = suggestionCandidate($this->import, 'PAG BOLETO PAPELARIA FICTICIA', 'Fornecedores', 'llm');

    expect(CategoryRule::shouldSuggestFor($guess))->toBeFalse();
});
