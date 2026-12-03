<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['user_id', 'telegram_id', 'chat_id', 'username'])]
class TelegramUser extends Model
{
    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'chat_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reportLogs(): HasMany
    {
        return $this->hasMany(ReportLog::class);
    }
}
