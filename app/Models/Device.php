<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Device extends Model
{
    protected $attributes = [
        'is_online' => false,
        'is_protected' => false,
        'is_blocked' => false,
        'dns_bypass_suspected' => false,
        'last_rx_bytes' => 0,
        'last_tx_bytes' => 0,
        'current_rx_bps' => 0,
        'current_tx_bps' => 0,
    ];

    protected $fillable = [
        'router_id',
        'ip_address',
        'mac_address',
        'hostname',
        'custom_label',
        'is_online',
        'is_protected',
        'is_blocked',
        'blocked_until',
        'block_reason',
        'bandwidth_limit_up',
        'bandwidth_limit_down',
        'queue_name',
        'dns_bypass_suspected',
        'last_rx_bytes',
        'last_tx_bytes',
        'current_rx_bps',
        'current_tx_bps',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'is_online' => 'boolean',
            'is_protected' => 'boolean',
            'is_blocked' => 'boolean',
            'blocked_until' => 'datetime',
            'dns_bypass_suspected' => 'boolean',
            'last_rx_bytes' => 'integer',
            'last_tx_bytes' => 'integer',
            'current_rx_bps' => 'integer',
            'current_tx_bps' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function trafficSamples(): HasMany
    {
        return $this->hasMany(DeviceTrafficSample::class);
    }

    public function domainActivities(): HasMany
    {
        return $this->hasMany(DomainActivity::class);
    }

    public function dnsBypassEvents(): HasMany
    {
        return $this->hasMany(DnsBypassEvent::class);
    }

    public function displayName(): string
    {
        return $this->custom_label ?: ($this->hostname ?: $this->ip_address);
    }
}
