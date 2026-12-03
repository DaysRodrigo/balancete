<?php

namespace App\Actions;

use App\Ai\Categorizer;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;

/**
 * Rule first (free, deterministic); the LLM only when no rule matches.
 * Embedding neighbors, enum rejection and review routing come in card #9.
 */
class CategorizeTransaction
{
    public function __construct(private Categorizer $categorizer) {}

    public function handle(Transaction $transaction): void
    {
        $rule = CategoryRule::matching($transaction->description_normalized);

        if ($rule !== null) {
            $transaction->update([
                'category_id' => $rule->category_id,
                'category_source' => 'rule',
                'confidence' => 1,
                'reason' => "Rule #{$rule->id}",
            ]);

            return;
        }

        $categories = Category::pluck('id', 'name');
        $result = $this->categorizer->categorize($transaction->description_raw, $categories->keys()->all());

        $transaction->update([
            'category_id' => $categories->get($result->category),
            'category_source' => 'llm',
            'confidence' => $result->confidence,
            'reason' => $result->reason,
        ]);
    }
}
