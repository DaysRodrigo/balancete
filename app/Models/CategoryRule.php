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

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
