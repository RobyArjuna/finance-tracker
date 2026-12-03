<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['user_id', 'category_id', 'month', 'amount'])]
class MonthlyBudget extends Model
{
    protected function casts(): array
    {
        return [
            'month' => 'immutable_date',
            'amount' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Null category = overall expense budget for the month. */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(BudgetNotification::class);
    }
}
