<?php

namespace App\Actions;

use App\Ai\Categorization;
use App\Ai\Categorizer;
use App\Ai\Embedder;
use App\Ai\InvalidAiResponse;
use App\Jobs\ParseImport;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use Pgvector\Laravel\Distance;

/**
 * Layer 1: an exact rule (free, deterministic), no LLM.
 * Layer 2: the 5 nearest transactions labeled by the user or a rule, with the same
 * direction, go to the LLM as examples. Every transaction gets an embedding, so it can
 * be a neighbor once it is labeled.
 *
 * The LLM answer is untrusted: a category outside the enum (only the categories whose
 * type matches the direction count), a confidence outside 0..1 or an unparseable answer
 * is rejected, retried once, and then the transaction stays uncategorized, which puts it
 * in the review queue.
 *
 * The stored confidence is ours, not the model's: the model's value capped by how many
 * examples agree with its choice (0.5 with no examples), and 0 when the description reads
 * like an instruction to the model.
 */
class CategorizeTransaction
{
    public const EXAMPLES = 5;

    public const MAX_EXAMPLE_LENGTH = 80;

    public const MAX_REASON_LENGTH = 300;

    /** Word starts that make a description look like a prompt injection (matched on the normalized text). */
    public const INSTRUCTION_MARKERS = ['ignore', 'classifique', 'instruc', 'prompt', 'system', 'assistant'];

    private const NO_EXAMPLES_AGREEMENT = 0.5;

    private const ATTEMPTS = 2;

    public function __construct(
        private Embedder $embedder,
        private Categorizer $categorizer,
    ) {}

    public static function looksLikeInstruction(string $normalizedDescription): bool
    {
        return preg_match('/\b(?:'.implode('|', self::INSTRUCTION_MARKERS).')/', $normalizedDescription) === 1;
    }

    public function handle(Transaction $transaction): void
    {
        $rule = CategoryRule::matching($transaction->description_normalized);

        if ($rule !== null) {
            // Saved before embedding, so an embedding failure never loses the rule result.
            $transaction->update([
                'category_id' => $rule->category_id,
                'category_source' => 'rule',
                'confidence' => 1,
                'reason' => "Rule #{$rule->id}",
            ]);
            $transaction->update(['embedding' => $this->embedder->embed($transaction->description_raw)]);

            return;
        }

        $this->categorizeWithLlm($transaction);
    }

    /**
     * Layer 2 alone. The eval (eval:categorize) calls it directly to measure the LLM without
     * rules; without examples it is the zero-shot baseline.
     */
    public function categorizeWithLlm(Transaction $transaction, bool $withExamples = true): void
    {
        $transaction->update(['embedding' => $this->embedder->embed($transaction->description_raw)]);

        // Money out is an expense, money in is income: the LLM only sees, and may only answer, matching categories.
        $categories = Category::where('type', $transaction->direction === 'out' ? 'expense' : 'income')->pluck('id', 'name');
        $examples = $withExamples ? $this->examples($transaction) : [];
        $result = $this->askLlm($transaction, $categories->keys()->all(), $examples);

        $transaction->update($result === null
            ? ['category_id' => null, 'category_source' => null, 'confidence' => null, 'reason' => null]
            : [
                'category_id' => $categories->get($result->category),
                'category_source' => 'llm',
                'confidence' => $this->confidence($transaction, $result, $examples),
                'reason' => mb_substr(preg_replace(ParseImport::CONTROL_CHARS, '', $result->reason), 0, self::MAX_REASON_LENGTH),
            ]);
    }

    /** @return list<array{description: string, category: string}> nearest first; LLM guesses never become examples */
    private function examples(Transaction $transaction): array
    {
        return $transaction->nearestNeighbors('embedding', Distance::Cosine)
            ->whereNotNull('category_id')
            ->whereIn('category_source', ['user', 'rule'])
            ->where('direction', $transaction->direction)
            // Same markers as looksLikeInstruction(); \m is the Postgres word start.
            ->whereRaw('description_normalized !~ ?', ['\m(?:'.implode('|', self::INSTRUCTION_MARKERS).')'])
            ->with('category:id,name')
            ->limit(self::EXAMPLES)
            ->get()
            ->map(fn (Transaction $neighbor) => [
                'description' => mb_substr($neighbor->description_raw, 0, self::MAX_EXAMPLE_LENGTH),
                'category' => $neighbor->category->name,
            ])
            ->all();
    }

    /** @param list<array{description: string, category: string}> $examples */
    private function confidence(Transaction $transaction, Categorization $result, array $examples): float
    {
        if (self::looksLikeInstruction($transaction->description_normalized)) {
            return 0;
        }

        $agreement = $examples === []
            ? self::NO_EXAMPLES_AGREEMENT
            : count(array_filter($examples, fn (array $example) => $example['category'] === $result->category)) / count($examples);

        // Whole hundredths, so the value fits decimal(3,2) exactly.
        return round(min($result->confidence, $agreement) * 100) / 100;
    }

    /** @param list<string> $categories  already restricted to the transaction direction */
    private function askLlm(Transaction $transaction, array $categories, array $examples): ?Categorization
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                $result = $this->categorizer->categorize($transaction->description_raw, $categories, $examples);
            } catch (InvalidAiResponse) {
                continue;
            }

            if (in_array($result->category, $categories, true)
                && $result->confidence >= 0 && $result->confidence <= 1) {
                return $result;
            }
        }

        return null;
    }
}
