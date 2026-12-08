<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use Pgvector\Laravel\HasNeighbors;
use Pgvector\Laravel\Vector;

class Transaction extends Model
{
    use HasNeighbors;

    protected $fillable = [
        'import_id',
        'occurred_on',
        'description_raw',
        'description_normalized',
        'amount_cents',
        'direction',
        'fingerprint',
        'category_id',
        'category_source',
        'confidence',
        'reason',
        'embedding',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
            'amount_cents' => 'integer',
            'confidence' => 'decimal:2',
            'embedding' => Vector::class,
        ];
    }

    /** The one normalization shared by the import (description, fingerprint) and the category rules. */
    public static function normalizeDescription(string $text): string
    {
        return Str::of($text)->ascii()->lower()->squish()->value();
    }

    /** The "Revisar" queue: no category, or an LLM guess below the configured confidence. */
    public function scopeNeedsReview(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereNull('category_id')
            ->orWhere(fn (Builder $q) => $q
                ->where('category_source', 'llm')
                ->where('confidence', '<', config('balancete.review_threshold'))));
    }

    /** A user label: the strongest signal, it leaves the review queue and becomes an example for the LLM. */
    public function labelByUser(int $categoryId, string $reason): void
    {
        $this->update([
            'category_id' => $categoryId,
            'category_source' => 'user',
            'confidence' => 1,
            'reason' => $reason,
        ]);
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function reconciliation(): HasOne
    {
        return $this->hasOne(Reconciliation::class);
    }
}
