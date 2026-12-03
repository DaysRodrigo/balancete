<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pgvector\Laravel\Vector;

class Transaction extends Model
{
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

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
