<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Router extends Model
{
    protected $fillable = [
        'name',
        'host',
        'port',
        'use_ssl',
        'read_username',
        'read_password',
        'write_username',
        'write_password',
        'wan_interface',
        'wan_capacity_mbps',
        'monitored_interfaces',
        'isp_ping_targets',
        'connection_read_limit',
        'polling_interval_seconds',
        'session_timeout_minutes',
        'technician_max_block_minutes',
        'raw_retention_days',
        'aggregate_retention_months',
        'work_hours_start',
        'work_hours_end',
        'work_hours_days',
        'status',
        'cpu_load',
        'memory_used_mb',
        'memory_total_mb',
        'uptime',
        'routeros_version',
        'last_polled_at',
        'last_error',
        'is_active',
    ];

    protected $hidden = [
        'read_username',
        'read_password',
        'write_username',
        'write_password',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'use_ssl' => 'boolean',
            'read_username' => 'encrypted',
            'read_password' => 'encrypted',
            'write_username' => 'encrypted',
            'write_password' => 'encrypted',
            'wan_capacity_mbps' => 'integer',
            'monitored_interfaces' => 'array',
            'isp_ping_targets' => 'array',
            'connection_read_limit' => 'integer',
            'polling_interval_seconds' => 'integer',
            'session_timeout_minutes' => 'integer',
            'technician_max_block_minutes' => 'integer',
            'raw_retention_days' => 'integer',
            'aggregate_retention_months' => 'integer',
            'work_hours_days' => 'array',
            'cpu_load' => 'integer',
            'memory_used_mb' => 'integer',
            'memory_total_mb' => 'integer',
            'last_polled_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function trafficMetrics(): HasMany
    {
        return $this->hasMany(TrafficMetric::class);
    }

    public function trafficAggregates(): HasMany
    {
        return $this->hasMany(TrafficAggregate::class);
    }

    public function domainActivities(): HasMany
    {
        return $this->hasMany(DomainActivity::class);
    }

    public function dnsBypassEvents(): HasMany
    {
        return $this->hasMany(DnsBypassEvent::class);
    }

    public function ispLinkChecks(): HasMany
    {
        return $this->hasMany(IspLinkCheck::class);
    }

    public function alertRules(): HasMany
    {
        return $this->hasMany(AlertRule::class);
    }

    public function alertEvents(): HasMany
    {
        return $this->hasMany(AlertEvent::class);
    }

    public function notificationSetting(): HasOne
    {
        return $this->hasOne(NotificationSetting::class);
    }

    public function hasReadCredentials(): bool
    {
        return filled($this->read_username) && filled($this->read_password);
    }

    public function hasWriteCredentials(): bool
    {
        return filled($this->write_username) && filled($this->write_password);
    }

    /**
     * Support single or comma-separated multi-WAN interfaces (e.g. "ether1-GMEDIA,ether7-STARLINK").
     *
     * @return array<int, string>
     */
    public function wanInterfaces(): array
    {
        $parts = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) $this->wan_interface)
        ))));

        return $parts !== [] ? $parts : ['ether1'];
    }

    public function primaryWanInterface(): string
    {
        return $this->wanInterfaces()[0];
    }

    /**
     * ISO day numbers (1=Mon .. 7=Sun) when work-hours access profiles are enforced.
     *
     * @return array<int, int>
     */
    public function workHoursDays(): array
    {
        $days = array_values(array_unique(array_filter(
            array_map('intval', is_array($this->work_hours_days) ? $this->work_hours_days : []),
            fn (int $d) => $d >= 1 && $d <= 7
        )));

        return $days !== [] ? $days : [1, 2, 3, 4, 5];
    }

    public function isWithinWorkHours(?Carbon $at = null): bool
    {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');
        $local = ($at ? $at->copy() : now())->timezone($tz);

        if (! in_array((int) $local->dayOfWeekIso, $this->workHoursDays(), true)) {
            return false;
        }

        $start = preg_match('/^\d{2}:\d{2}$/', (string) $this->work_hours_start) ? $this->work_hours_start : '08:00';
        $end = preg_match('/^\d{2}:\d{2}$/', (string) $this->work_hours_end) ? $this->work_hours_end : '17:00';
        $current = $local->format('H:i');

        if ($start <= $end) {
            return $current >= $start && $current < $end;
        }

        return $current >= $start || $current < $end;
    }
}
