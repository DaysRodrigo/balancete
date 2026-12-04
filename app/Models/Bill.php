<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Bill extends Model
{
    /** The database defaults, so a bill just created in memory already has them. */
    protected $attributes = ['direction' => 'out', 'status' => 'open'];

    protected $fillable = ['counterparty', 'amount_cents', 'due_on', 'status', 'direction'];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'due_on' => 'date',
        ];
    }

    public function reconciliation(): HasOne
    {
        return $this->hasOne(Reconciliation::class);
    }
}
