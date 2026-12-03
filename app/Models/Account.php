<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bank, e-wallet or marketplace balance (BCA, Mandiri, Krom, Shopee, ...). */
#[Fillable(['user_id', 'name', 'opening_balance'])]
class Account extends Model
{
    protected function casts(): array
    {
        return ['opening_balance' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
