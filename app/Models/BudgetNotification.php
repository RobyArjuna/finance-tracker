<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['monthly_budget_id', 'threshold', 'sent_at'])]
class BudgetNotification extends Model
{
    protected function casts(): array
    {
        return [
            'threshold' => 'integer',
            'sent_at' => 'immutable_datetime',
        ];
    }

    public function monthlyBudget(): BelongsTo
    {
        return $this->belongsTo(MonthlyBudget::class);
    }
}
