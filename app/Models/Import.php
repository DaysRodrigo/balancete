<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Import extends Model
{
    protected $fillable = [
        'file_name',
        'file_hash',
        'account',
        'status',
        'rows_read',
        'rows_new',
        'rows_duplicated',
        'rows_failed',
    ];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'rows_read' => 'integer',
            'rows_new' => 'integer',
            'rows_duplicated' => 'integer',
            'rows_failed' => 'integer',
        ];
    }

    /** Path on the "local" disk. Derived from the id so the user-provided name never becomes a path. */
    public function storagePath(): string
    {
        return "imports/{$this->id}.csv";
    }

    /** @return HasMany<Transaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
