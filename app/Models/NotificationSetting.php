<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationSetting extends Model
{
    protected $fillable = [
        'router_id',
        'telegram_bot_token',
        'telegram_chat_id',
        'telegram_enabled',
        'daily_report_enabled',
        'daily_report_time',
        'weekly_report_enabled',
        'weekly_report_day',
    ];

    protected $hidden = [
        'telegram_bot_token',
        'telegram_chat_id',
    ];

    protected function casts(): array
    {
        return [
            'telegram_bot_token' => 'encrypted',
            'telegram_chat_id' => 'encrypted',
            'telegram_enabled' => 'boolean',
            'daily_report_enabled' => 'boolean',
            'weekly_report_enabled' => 'boolean',
            'weekly_report_day' => 'integer',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function isConfigured(): bool
    {
        return filled($this->telegram_bot_token) && filled($this->telegram_chat_id);
    }
}
