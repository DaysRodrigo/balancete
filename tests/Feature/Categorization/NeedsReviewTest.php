<?php

use App\Models\Category;
use App\Models\Import;
use App\Models\Transaction;
use Database\Seeders\CategorySeeder;

beforeEach(function () {
    $this->seed(CategorySeeder::class);
    $this->import = Import::create(['file_name' => 'extrato.csv', 'file_hash' => hash('sha256', 'review'), 'account' => 'Banco Falso 0001']);
});

function reviewCandidate(Import $import, string $description, ?string $source, ?float $confidence): Transaction
{
    return Transaction::create([
        'import_id' => $import->id,
        'occurred_on' => '2026-07-01',
        'description_raw' => $description,
        'description_normalized' => Transaction::normalizeDescription($description),
        'amount_cents' => 1000,
        'direction' => 'out',
        'fingerprint' => hash('sha256', $description),
        'category_id' => $source === null ? null : Category::where('name', 'Telecom')->value('id'),
        'category_source' => $source,
        'confidence' => $confidence,
    ]);
}

it('lists uncategorized and low-confidence LLM transactions for review', function () {
    reviewCandidate($this->import, 'UNCATEGORIZED', null, null);
    reviewCandidate($this->import, 'LLM LOW', 'llm', 0.69);
    reviewCandidate($this->import, 'LLM AT THRESHOLD', 'llm', 0.70);
    reviewCandidate($this->import, 'LLM HIGH', 'llm', 0.95);
    reviewCandidate($this->import, 'RULE', 'rule', 1);
    reviewCandidate($this->import, 'USER LOW', 'user', 0.10);

    expect(Transaction::needsReview()->pluck('description_raw')->sort()->values()->all())
        ->toBe(['LLM LOW', 'UNCATEGORIZED']);
});

it('reads the review threshold from config', function () {
    config(['balancete.review_threshold' => 0.9]);
    reviewCandidate($this->import, 'LLM 0.85', 'llm', 0.85);
    reviewCandidate($this->import, 'LLM 0.95', 'llm', 0.95);

    expect(Transaction::needsReview()->pluck('description_raw')->all())->toBe(['LLM 0.85']);
});

it('defaults the review threshold to 0.7', function () {
    expect(config('balancete.review_threshold'))->toBe(0.7);
});
