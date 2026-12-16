<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainActivity extends Model
{
    protected $fillable = [
        'router_id',
        'device_id',
        'service_category_id',
        'domain',
        'sample_targets',
        'is_cdn_estimate',
        'is_dns_unmonitored',
        'rx_bytes',
        'tx_bytes',
        'last_snapshot_rx_bytes',
        'last_snapshot_tx_bytes',
        'rx_bps',
        'tx_bps',
        'started_at',
        'last_seen_at',
        'ended_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'is_cdn_estimate' => 'boolean',
            'is_dns_unmonitored' => 'boolean',
            'rx_bytes' => 'integer',
            'tx_bytes' => 'integer',
            'last_snapshot_rx_bytes' => 'integer',
            'last_snapshot_tx_bytes' => 'integer',
            'rx_bps' => 'integer',
            'tx_bps' => 'integer',
            'started_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function serviceCategory(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class);
    }

    public function durationSeconds(): int
    {
        $end = $this->status === 'ended' && $this->ended_at
            ? $this->ended_at
            : $this->last_seen_at;

        return max(0, (int) $this->started_at->diffInSeconds($end));
    }
}
