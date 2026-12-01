<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A balance top-up. `amount` is in minor units (cents); a user's balance is the sum of their transactions.
 */
class Transaction extends Model
{
    /** Rows are immutable records; topped_up_at is the only date. */
    public $timestamps = false;

    protected $fillable = ['amount', 'topped_up_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'topped_up_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
