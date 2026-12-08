<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Layer 1 of the categorization: a rule matches when the normalized transaction
 * description contains its pattern. The pattern is stored already normalized.
 */
class CategoryRule extends Model
{
    public const MIN_PATTERN_LENGTH = 3;

    /** Identical user labels (same normalized description and category) before a rule is suggested. */
    public const SUGGEST_AFTER = 3;

    protected $fillable = ['pattern', 'category_id'];

    /**
     * Literal substring match (position(), not LIKE: % and _ in a pattern are
     * plain characters). The longest pattern wins; ties go to the oldest rule.
     */
    public static function matching(string $normalizedDescription): ?self
    {
        return static::query()
            ->whereRaw('position(pattern in ?) > 0', [$normalizedDescription])
            ->orderByRaw('length(pattern) desc')
            ->orderBy('id')
            ->first();
    }

    /**
     * Labels the existing transactions this rule matches, as if it had existed at import.
     * Only LLM guesses and uncategorized rows: a user label or another rule was a choice.
     *
     * @return int how many transactions changed
     */
    public function applyToExisting(): int
    {
        return Transaction::query()
            ->whereRaw('position(? in description_normalized) > 0', [$this->pattern])
            ->where(fn ($q) => $q->whereNull('category_id')->orWhere('category_source', 'llm'))
            ->update([
                'category_id' => $this->category_id,
                'category_source' => 'rule',
                'confidence' => 1,
                'reason' => "Rule #{$this->id}",
            ]);
    }

    /** True once the user labeled this description with this category enough times and no rule covers it yet. */
    public static function shouldSuggestFor(Transaction $transaction): bool
    {
        if ($transaction->category_source !== 'user' || $transaction->category_id === null) {
            return false;
        }

        $labels = Transaction::query()
            ->where('category_source', 'user')
            ->where('category_id', $transaction->category_id)
            ->where('description_normalized', $transaction->description_normalized)
            ->count();

        return $labels >= self::SUGGEST_AFTER && static::matching($transaction->description_normalized) === null;
    }

    protected function pattern(): Attribute
    {
        return Attribute::make(set: function (string $value) {
            $normalized = Transaction::normalizeDescription($value);

            if (strlen($normalized) < self::MIN_PATTERN_LENGTH) {
                throw new InvalidArgumentException('A rule pattern needs at least '.self::MIN_PATTERN_LENGTH.' characters.');
            }

            return $normalized;
        });
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
