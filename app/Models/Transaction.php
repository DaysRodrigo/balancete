<?php

namespace App\Models;

use App\Actions\LoadEvalDataset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Pgvector\Laravel\HasNeighbors;
use Pgvector\Laravel\Vector;

/** @property Carbon $occurred_on */
class Transaction extends Model
{
    use HasNeighbors;

    public const REASON_CONFIRMED = 'Confirmed by the user';

    public const REASON_CORRECTED = 'Corrected by the user';

    /** Reasons the app writes, stored in English and translated on display. */
    public const FIXED_REASONS = [self::REASON_CONFIRMED, self::REASON_CORRECTED, LoadEvalDataset::REASON];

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

    /** The LLM reason is untrusted text: shown as written, never looked up as a translation key. */
    public function displayReason(): ?string
    {
        if ($this->reason === null || $this->category_source === 'llm') {
            return $this->reason;
        }
        if ($this->category_source === 'rule' && preg_match('/^Rule #(\d+)$/', $this->reason, $match)) {
            return __('Rule #:id', ['id' => $match[1]]);
        }

        return in_array($this->reason, self::FIXED_REASONS, true) ? __($this->reason) : $this->reason;
    }

    /** @return BelongsTo<Import, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return HasOne<Reconciliation, $this> */
    public function reconciliation(): HasOne
    {
        return $this->hasOne(Reconciliation::class);
    }
}
