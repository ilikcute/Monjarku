<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'router_id',
        'alert_rule_id',
        'event_type',
        'severity',
        'title',
        'message',
        'current_value',
        'telegram_status',
        'telegram_error',
        'telegram_attempts',
        'sent_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'telegram_attempts' => 'integer',
            'sent_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function alertRule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class);
    }
}
