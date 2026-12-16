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

    /**
     * Canonical default alert rules seeded for each router.
     *
     * @return array<int, array{name: string, metric_type: string, threshold_value: int, duration_minutes: int, cooldown_minutes: int}>
     */
    public static function defaultDefinitions(): array
    {
        return [
            ['name' => 'Bandwidth WAN Hampir Penuh', 'metric_type' => self::METRIC_WAN_BANDWIDTH, 'threshold_value' => 85, 'duration_minutes' => 3, 'cooldown_minutes' => 15],
            ['name' => 'Link ISP Terputus', 'metric_type' => self::METRIC_ISP_DOWN, 'threshold_value' => 3, 'duration_minutes' => 1, 'cooldown_minutes' => 15],
            ['name' => 'Router MikroTik Tidak Terjangkau', 'metric_type' => self::METRIC_ROUTER_OFFLINE, 'threshold_value' => 1, 'duration_minutes' => 1, 'cooldown_minutes' => 15],
            ['name' => 'User Melebihi Batas Bandwidth', 'metric_type' => self::METRIC_USER_BANDWIDTH, 'threshold_value' => 25, 'duration_minutes' => 2, 'cooldown_minutes' => 15],
            ['name' => 'CPU Router Tinggi', 'metric_type' => self::METRIC_ROUTER_CPU, 'threshold_value' => 80, 'duration_minutes' => 2, 'cooldown_minutes' => 15],
            ['name' => 'Deteksi Bypass DNS', 'metric_type' => self::METRIC_DNS_BYPASS, 'threshold_value' => 1, 'duration_minutes' => 1, 'cooldown_minutes' => 30],
            ['name' => 'Polling Terhenti (> 5 Menit)', 'metric_type' => self::METRIC_POLLING_STALLED, 'threshold_value' => 5, 'duration_minutes' => 5, 'cooldown_minutes' => 15],
        ];
    }
}
