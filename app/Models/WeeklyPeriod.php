<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['number', 'start_date', 'end_date'])]
class WeeklyPeriod extends Model
{
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'start_date' => 'immutable_date',
            'end_date' => 'immutable_date',
        ];
    }

    /** "WEEK 01", "WEEK 00", "WEEK -01". */
    public function label(): string
    {
        return sprintf('WEEK %s%02d', $this->number < 0 ? '-' : '', abs($this->number));
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
