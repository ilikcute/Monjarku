<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlertRule extends Model
{
    public const METRIC_WAN_BANDWIDTH = 'wan_bandwidth_percent';

    public const METRIC_ISP_DOWN = 'isp_down';

    public const METRIC_ROUTER_OFFLINE = 'router_offline';

    public const METRIC_USER_BANDWIDTH = 'user_bandwidth_mbps';

    public const METRIC_ROUTER_CPU = 'router_cpu_percent';

    public const METRIC_DNS_BYPASS = 'dns_bypass';

    public const METRIC_POLLING_STALLED = 'polling_stalled';

    protected $fillable = [
        'router_id',
        'name',
        'metric_type',
        'threshold_value',
        'duration_minutes',
        'cooldown_minutes',
        'is_active',
        'is_currently_firing',
        'last_triggered_at',
    ];

    protected function casts(): array
    {
        return [
            'threshold_value' => 'float',
            'duration_minutes' => 'integer',
            'cooldown_minutes' => 'integer',
            'is_active' => 'boolean',
            'is_currently_firing' => 'boolean',
            'last_triggered_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AlertEvent::class);
    }
}
