<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IspLinkCheck extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'router_id',
        'target',
        'status',
        'latency_ms',
        'packet_loss_percent',
        'consecutive_failures',
        'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'latency_ms' => 'float',
            'packet_loss_percent' => 'integer',
            'consecutive_failures' => 'integer',
            'checked_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }
}
