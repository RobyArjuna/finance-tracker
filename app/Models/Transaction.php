<?php

namespace App\Models;

use App\Enums\TransactionType;
use App\Services\WeeklyPeriodService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'type', 'category_id', 'account_id', 'amount', 'transaction_date', 'description', 'source'])]
class Transaction extends Model
{
    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'amount' => 'integer',
            'transaction_date' => 'immutable_date',
        ];
    }

    protected static function booted(): void
    {
        // The weekly period always follows the transaction date, including when it is edited.
        static::saving(function (Transaction $transaction) {
            if ($transaction->weekly_period_id === null || $transaction->isDirty('transaction_date')) {
                $transaction->weekly_period_id = app(WeeklyPeriodService::class)
                    ->forDate($transaction->transaction_date)->id;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function weeklyPeriod(): BelongsTo
    {
        return $this->belongsTo(WeeklyPeriod::class);
    }
}
