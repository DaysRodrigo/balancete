<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Bill extends Model
{
    protected $fillable = ['counterparty', 'amount_cents', 'due_on', 'status'];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'due_on' => 'date',
        ];
    }
}
