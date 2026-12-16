<?php

namespace App\Services;

use App\Jobs\SendTelegramAlertJob;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\IspLinkCheck;
use App\Models\Router;
use App\Models\TrafficMetric;
use Illuminate\Support\Facades\Cache;

class AlertEvaluatorService
{
    public function __construct(private readonly BandwidthCalculator $calculator) {}

    /**
     * Evaluate active alert rules for a router under a per-router lock so concurrent scheduler commands never duplicate alerts.
     *
     * @param  array<int, string>|null  $onlyMetricTypes
     * @return array<int, AlertEvent>
     */
    public function evaluate(Router $router, ?array $onlyMetricTypes = null): array
    {
        $lock = Cache::lock("netwatch:alerts:{$router->id}", 30);
        if (! $lock->get()) {
            return [];
        }

        try {
            $rules = AlertRule::query()
                ->where('router_id', $router->id)
                ->where('is_active', true)
                ->when($onlyMetricTypes !== null, fn ($q) => $q->whereIn('metric_type', $onlyMetricTypes))
                ->get();

            $createdEvents = [];

            foreach ($rules as $rule) {
                $evaluation = $this->checkRule($router, $rule);

                if ($evaluation['triggered']) {
                    $inCooldown = $rule->last_triggered_at !== null
                        && $rule->last_triggered_at->copy()->addMinutes($rule->cooldown_minutes)->isFuture();

                    if (! $inCooldown) {
                        $event = AlertEvent::create([
                            'router_id' => $router->id,
                            'alert_rule_id' => $rule->id,
                            'event_type' => 'triggered',
                            'severity' => $evaluation['severity'],
                            'title' => $rule->name,
                            'message' => $evaluation['message'],
                            'current_value' => $evaluation['current_value'],
                            'telegram_status' => 'pending',
                            'created_at' => now(),
                        ]);

                        $rule->update([
                            'is_currently_firing' => true,
                            'last_triggered_at' => now(),
                        ]);

                        SendTelegramAlertJob::dispatch($event->id);
                        $createdEvents[] = $event;
                    }
                } elseif ($rule->is_currently_firing) {
                    $event = AlertEvent::create([
                        'router_id' => $router->id,
                        'alert_rule_id' => $rule->id,
                        'event_type' => 'resolved',
                        'severity' => 'info',
                        'title' => "{$rule->name} — Kembali Normal",
                        'message' => $evaluation['resolved_message'],
                        'current_value' => $evaluation['current_value'],
                        'telegram_status' => 'pending',
                        'created_at' => now(),
                    ]);

                    $rule->update(['is_currently_firing' => false]);

                    SendTelegramAlertJob::dispatch($event->id);
                    $createdEvents[] = $event;
                }
            }

            return $createdEvents;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{triggered: bool, severity: string, message: string, resolved_message: string, current_value: string}
     */
    private function checkRule(Router $router, AlertRule $rule): array
    {
        return match ($rule->metric_type) {
            AlertRule::METRIC_ROUTER_OFFLINE => $this->checkRouterOffline($router),
            AlertRule::METRIC_WAN_BANDWIDTH => $this->checkWanBandwidth($router, $rule),
            AlertRule::METRIC_ISP_DOWN => $this->checkIspDown($router),
            AlertRule::METRIC_USER_BANDWIDTH => $this->checkUserBandwidth($router, $rule),
            AlertRule::METRIC_ROUTER_CPU => $this->checkRouterCpu($router, $rule),
            AlertRule::METRIC_DNS_BYPASS => $this->checkDnsBypass($router, $rule),
            AlertRule::METRIC_POLLING_STALLED => $this->checkPollingStalled($router, $rule),
            default => [
                'triggered' => false,
                'severity' => 'info',
                'message' => '',
                'resolved_message' => '',
                'current_value' => '-',
            ],
        };
    }

    /**
     * @return array{triggered: bool, severity: string, message: string, resolved_message: string, current_value: string}
     */
    private function checkRouterOffline(Router $router): array
    {
        $offline = $router->status === 'offline';

        return [
            'triggered' => $offline,
            'severity' => 'critical',
            'message' => $offline
                ? 'Router tidak dapat dijangkau: '.($router->last_error ?: 'Koneksi timeout.')
                : 'Router terhubung.',
            'resolved_message' => "Router {$router->name} kembali online dan merespons API.",
            'current_value' => $offline ? 'OFFLINE' : 'ONLINE',
        ];
    }

    /**
     * @return array{triggered: bool, severity: string, message: string, resolved_message: string, current_value: string}
     */
    private function checkWanBandwidth(Router $router, AlertRule $rule): array
    {
        $threshold = (float) ($rule->threshold_value ?? 85);
        $capacityBps = max(1, $router->wan_capacity_mbps) * 1_000_000;
        $since = now()->subMinutes(max(1, $rule->duration_minutes));

        $samples = TrafficMetric::query()
            ->where('router_id', $router->id)
            ->whereIn('interface_name', $router->wanInterfaces())
            ->where('recorded_at', '>=', $since)
            ->get();

        if ($samples->isEmpty()) {
            return [
                'triggered' => false,
                'severity' => 'warning',
                'message' => '',
                'resolved_message' => 'Traffic WAN kembali normal.',
                'current_value' => '0%',
            ];
        }

        // Sum multi-WAN interfaces per minute bucket before measuring utilization against combined WAN capacity.
        $buckets = $samples
            ->groupBy(fn (TrafficMetric $m) => $m->recorded_at->format('Y-m-d H:i'))
            ->map(fn ($group) => max((int) $group->sum('rx_bps'), (int) $group->sum('tx_bps')))
            ->values();

        $avgPeakBps = (int) round($buckets->avg());
        $percent = round(($avgPeakBps / $capacityBps) * 100, 1);

        // Require full duration_minutes of minute buckets above threshold so 1-minute startup spikes never trigger.
        $requiredBuckets = max(1, (int) $rule->duration_minutes);
        $allAbove = $buckets->count() >= $requiredBuckets
            && $buckets->every(
                fn (int $bps) => (($bps / $capacityBps) * 100) >= $threshold
            );
        $triggered = $percent >= $threshold && ($requiredBuckets <= 1 || $allAbove);

        return [
            'triggered' => $triggered,
            'severity' => $percent >= 95 ? 'critical' : 'warning',
            'message' => "Traffic WAN ({$router->wan_interface}) mencapai {$percent}% ({$this->calculator->formatRate($avgPeakBps)} dari {$router->wan_capacity_mbps} Mbps) selama {$rule->duration_minutes} menit.",
            'resolved_message' => "Traffic WAN ({$router->wan_interface}) kembali turun ke {$percent}% ({$this->calculator->formatRate($avgPeakBps)}).",
            'current_value' => "{$percent}%",
        ];
    }

    /**
     * @return array{triggered: bool, severity: string, message: string, resolved_message: string, current_value: string}
     */
    private function checkIspDown(Router $router): array
    {
        $targets = $router->isp_ping_targets ?: ['8.8.8.8'];
        $latestPerTarget = [];

        foreach ($targets as $target) {
            $check = IspLinkCheck::query()
                ->where('router_id', $router->id)
                ->where('target', $target)
                ->orderByDesc('checked_at')
                ->orderByDesc('id')
                ->first();

            if ($check) {
                $latestPerTarget[] = $check;
            }
        }

        if ($latestPerTarget === []) {
            return [
                'triggered' => false,
                'severity' => 'critical',
                'message' => '',
                'resolved_message' => 'Link ISP kembali normal.',
                'current_value' => 'N/A',
            ];
        }

        $allDown = collect($latestPerTarget)->every(fn (IspLinkCheck $c) => $c->status === 'down');
        $avgLatency = collect($latestPerTarget)->whereNotNull('latency_ms')->avg('latency_ms');

        return [
            'triggered' => $allDown,
            'severity' => 'critical',
            'message' => 'Semua target ping ISP ('.implode(', ', $targets).') berstatus DOWN setelah beberapa kali gagal berturut-turut.',
            'resolved_message' => 'Link ISP kembali UP dengan rata-rata latency '.round((float) $avgLatency, 1).' ms.',
            'current_value' => $allDown ? 'DOWN' : round((float) $avgLatency, 1).' ms',
        ];
    }

    /**
     * @return array{triggered: bool, severity: string, message: string, resolved_message: string, current_value: string}
     */
    private function checkUserBandwidth(Router $router, AlertRule $rule): array
    {
        $thresholdMbps = (float) ($rule->threshold_value ?? 25);
        $thresholdBps = (int) round($thresholdMbps * 1_000_000);
        $durationMinutes = max(1, (int) $rule->duration_minutes);

        $candidates = Device::query()
            ->where('router_id', $router->id)
            ->where('is_online', true)
            ->whereRaw('(current_rx_bps + current_tx_bps) >= ?', [$thresholdBps])
            ->orderByRaw('(current_rx_bps + current_tx_bps) DESC')
            ->get();

        $topDevice = $candidates->first()
            ?? Device::query()
                ->where('router_id', $router->id)
                ->where('is_online', true)
                ->orderByRaw('(current_rx_bps + current_tx_bps) DESC')
                ->first();

        $offender = null;
        if ($durationMinutes <= 1) {
            $offender = $candidates->first();
        } else {
            $intervalSeconds = max(15, (int) ($router->polling_interval_seconds ?: 60));
            $requiredSamples = max(2, (int) ceil(($durationMinutes * 60) / $intervalSeconds));
            $windowStart = now()->subMinutes($durationMinutes + 1);

            foreach ($candidates as $device) {
                $samples = DeviceTrafficSample::query()
                    ->where('router_id', $router->id)
                    ->where('device_id', $device->id)
                    ->where('recorded_at', '>=', $windowStart)
                    ->orderByDesc('recorded_at')
                    ->orderByDesc('id')
                    ->limit($requiredSamples)
                    ->get();

                $sustained = $samples->count() >= $requiredSamples
                    && $samples->every(fn (DeviceTrafficSample $s) => ($s->rx_bps + $s->tx_bps) >= $thresholdBps);

                if ($sustained) {
                    $offender = $device;
                    break;
                }
            }
        }

        $displayDevice = $offender ?? $topDevice;
        $totalBps = $displayDevice ? ($displayDevice->current_rx_bps + $displayDevice->current_tx_bps) : 0;
        $triggered = $offender !== null;

        return [
            'triggered' => $triggered,
            'severity' => 'warning',
            'message' => $offender
                ? "Perangkat {$offender->displayName()} ({$offender->ip_address}) memakai {$this->calculator->formatRate($totalBps)} (melebihi batas {$thresholdMbps} Mbps"
                    .($durationMinutes > 1 ? " selama {$durationMinutes} menit)." : ').')
                : '',
            'resolved_message' => 'Tidak ada perangkat yang melebihi batas pemakaian bandwidth.',
            'current_value' => $this->calculator->formatRate($totalBps),
        ];
    }

    /**
     * @return array{triggered: bool, severity: string, message: string, resolved_message: string, current_value: string}
     */
    private function checkRouterCpu(Router $router, AlertRule $rule): array
    {
        $threshold = (float) ($rule->threshold_value ?? 80);
        $isHigh = $router->status === 'online' && $router->cpu_load >= $threshold;
        $durationMinutes = max(1, (int) $rule->duration_minutes);
        $streakKey = "netwatch:alert_cpu_high_since:{$router->id}:{$rule->id}";

        if (! $isHigh) {
            Cache::forget($streakKey);
            $triggered = false;
        } elseif ($durationMinutes <= 1) {
            $triggered = true;
        } else {
            $sinceTs = Cache::get($streakKey);
            if ($sinceTs === null) {
                $sinceTs = now()->timestamp;
                Cache::put($streakKey, $sinceTs, now()->addMinutes($durationMinutes + 10));
            }
            $elapsedMinutes = (now()->timestamp - (int) $sinceTs) / 60;
            $triggered = $elapsedMinutes >= ($durationMinutes - 1);
        }

        return [
            'triggered' => $triggered,
            'severity' => $router->cpu_load >= 90 ? 'critical' : 'warning',
            'message' => "Beban CPU router {$router->name} mencapai {$router->cpu_load}% (ambang {$threshold}%"
                .($durationMinutes > 1 ? " selama {$durationMinutes} menit)." : ').'),
            'resolved_message' => "Beban CPU router {$router->name} kembali normal di {$router->cpu_load}%.",
            'current_value' => "{$router->cpu_load}%",
        ];
    }

    /**
     * @return array{triggered: bool, severity: string, message: string, resolved_message: string, current_value: string}
     */
    private function checkDnsBypass(Router $router, AlertRule $rule): array
    {
        // Use a rolling cooldown window instead of last_triggered_at so DNS bypass does not emit a false "resolved" 1 minute after firing.
        $windowMinutes = max(5, (int) $rule->cooldown_minutes);
        $since = now()->subMinutes($windowMinutes);
        $recent = DnsBypassEvent::query()
            ->where('router_id', $router->id)
            ->where('last_detected_at', '>=', $since)
            ->orderByDesc('last_detected_at')
            ->get();

        $triggered = $recent->isNotEmpty();
        $sample = $recent->first();

        return [
            'triggered' => $triggered,
            'severity' => 'warning',
            'message' => $sample
                ? "Terdeteksi {$recent->count()} perangkat mencoba DNS di luar router (terbaru: {$sample->source_ip} via {$sample->bypass_type})."
                : '',
            'resolved_message' => "Tidak ada percobaan bypass DNS baru dalam {$windowMinutes} menit terakhir.",
            'current_value' => "{$recent->count()} perangkat",
        ];
    }

    /**
     * @return array{triggered: bool, severity: string, message: string, resolved_message: string, current_value: string}
     */
    private function checkPollingStalled(Router $router, AlertRule $rule): array
    {
        $maxStalledMinutes = (int) ($rule->threshold_value ?? config('netwatch.polling_stalled_minutes', 5));
        $stalled = $router->last_polled_at === null
            || $router->last_polled_at->copy()->addMinutes($maxStalledMinutes)->isPast();

        $minutesAgo = $router->last_polled_at ? (int) $router->last_polled_at->diffInMinutes(now()) : 999;

        return [
            'triggered' => $stalled,
            'severity' => 'critical',
            'message' => "Polling NetWatch untuk {$router->name} berhenti selama {$minutesAgo} menit (batas {$maxStalledMinutes} menit). Periksa cron scheduler atau worker.",
            'resolved_message' => "Polling NetWatch untuk {$router->name} kembali berjalan normal.",
            'current_value' => "{$minutesAgo} menit",
        ];
    }
}
