<?php

namespace App\Services;

use App\Models\AlertEvent;
use App\Models\CategoryTrafficSample;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\DomainActivity;
use App\Models\IspLinkCheck;
use App\Models\Router;
use App\Models\TrafficAggregate;
use App\Models\TrafficMetric;
use Illuminate\Support\Carbon;

class DataRetentionService
{
    /**
     * Aggregate raw traffic metrics into hourly and daily buckets (FR-11).
     */
    public function aggregate(Router $router): int
    {
        $upserted = 0;
        $tz = config('netwatch.timezone', 'Asia/Jakarta');
        $dbTz = config('app.timezone', 'UTC');
        $intervalSec = max(1, $router->polling_interval_seconds);

        // Stream plain stdClass rows (toBase) to avoid hydrating thousands of Eloquent models in RAM.
        $hourlyBuckets = [];
        $rawMetrics = TrafficMetric::query()
            ->select(['interface_name', 'rx_bps', 'tx_bps', 'recorded_at'])
            ->where('router_id', $router->id)
            ->where('recorded_at', '>=', now()->subHours(48))
            ->orderBy('recorded_at')
            ->toBase()
            ->cursor();

        foreach ($rawMetrics as $m) {
            $bucket = Carbon::parse((string) $m->recorded_at, $dbTz)->startOfHour()->utc()->toDateTimeString();
            $key = "{$m->interface_name}|{$bucket}";
            $rx = (int) $m->rx_bps;
            $tx = (int) $m->tx_bps;

            if (! isset($hourlyBuckets[$key])) {
                $hourlyBuckets[$key] = [
                    'iface' => (string) $m->interface_name,
                    'bucket' => $bucket,
                    'rx_sum' => 0,
                    'tx_sum' => 0,
                    'rx_max' => 0,
                    'tx_max' => 0,
                    'count' => 0,
                ];
            }
            $hourlyBuckets[$key]['rx_sum'] += $rx;
            $hourlyBuckets[$key]['tx_sum'] += $tx;
            $hourlyBuckets[$key]['rx_max'] = max($hourlyBuckets[$key]['rx_max'], $rx);
            $hourlyBuckets[$key]['tx_max'] = max($hourlyBuckets[$key]['tx_max'], $tx);
            $hourlyBuckets[$key]['count']++;
        }

        foreach ($hourlyBuckets as $b) {
            $count = $b['count'];
            $avgRx = (int) round($b['rx_sum'] / $count);
            $avgTx = (int) round($b['tx_sum'] / $count);

            TrafficAggregate::updateOrCreate(
                [
                    'router_id' => $router->id,
                    'interface_name' => $b['iface'],
                    'granularity' => 'hourly',
                    'bucket_start' => $b['bucket'],
                ],
                [
                    'avg_rx_bps' => $avgRx,
                    'max_rx_bps' => $b['rx_max'],
                    'avg_tx_bps' => $avgTx,
                    'max_tx_bps' => $b['tx_max'],
                    'total_rx_bytes' => (int) round(($avgRx / 8) * $intervalSec * $count),
                    'total_tx_bytes' => (int) round(($avgTx / 8) * $intervalSec * $count),
                    'sample_count' => $count,
                ]
            );
            $upserted++;
        }

        // Roll hourly buckets from the past 14 days into local-timezone (WIB) daily buckets.
        $dailyBuckets = [];
        $hourlyRows = TrafficAggregate::query()
            ->select(['interface_name', 'bucket_start', 'avg_rx_bps', 'max_rx_bps', 'avg_tx_bps', 'max_tx_bps', 'total_rx_bytes', 'total_tx_bytes', 'sample_count'])
            ->where('router_id', $router->id)
            ->where('granularity', 'hourly')
            ->where('bucket_start', '>=', now()->subDays(14))
            ->toBase()
            ->cursor();

        foreach ($hourlyRows as $a) {
            $dayBucket = Carbon::parse((string) $a->bucket_start, $dbTz)->timezone($tz)->startOfDay()->utc()->toDateTimeString();
            $key = "{$a->interface_name}|{$dayBucket}";

            if (! isset($dailyBuckets[$key])) {
                $dailyBuckets[$key] = [
                    'iface' => (string) $a->interface_name,
                    'bucket' => $dayBucket,
                    'rx_avg_sum' => 0,
                    'tx_avg_sum' => 0,
                    'rx_max' => 0,
                    'tx_max' => 0,
                    'rx_bytes' => 0,
                    'tx_bytes' => 0,
                    'samples' => 0,
                    'count' => 0,
                ];
            }
            $dailyBuckets[$key]['rx_avg_sum'] += (int) $a->avg_rx_bps;
            $dailyBuckets[$key]['tx_avg_sum'] += (int) $a->avg_tx_bps;
            $dailyBuckets[$key]['rx_max'] = max($dailyBuckets[$key]['rx_max'], (int) $a->max_rx_bps);
            $dailyBuckets[$key]['tx_max'] = max($dailyBuckets[$key]['tx_max'], (int) $a->max_tx_bps);
            $dailyBuckets[$key]['rx_bytes'] += (int) $a->total_rx_bytes;
            $dailyBuckets[$key]['tx_bytes'] += (int) $a->total_tx_bytes;
            $dailyBuckets[$key]['samples'] += (int) $a->sample_count;
            $dailyBuckets[$key]['count']++;
        }

        foreach ($dailyBuckets as $d) {
            TrafficAggregate::updateOrCreate(
                [
                    'router_id' => $router->id,
                    'interface_name' => $d['iface'],
                    'granularity' => 'daily',
                    'bucket_start' => $d['bucket'],
                ],
                [
                    'avg_rx_bps' => (int) round($d['rx_avg_sum'] / $d['count']),
                    'max_rx_bps' => $d['rx_max'],
                    'avg_tx_bps' => (int) round($d['tx_avg_sum'] / $d['count']),
                    'max_tx_bps' => $d['tx_max'],
                    'total_rx_bytes' => $d['rx_bytes'],
                    'total_tx_bytes' => $d['tx_bytes'],
                    'sample_count' => $d['samples'],
                ]
            );
            $upserted++;
        }

        return $upserted;
    }

    /**
     * Prune expired raw telemetry & domain activity (30 days) and aggregates/alerts (12 months) per FR-11.
     *
     * @return array<string, int>
     */
    public function prune(Router $router): array
    {
        $rawCutoff = now()->subDays(max(1, $router->raw_retention_days));
        $aggCutoff = now()->subMonths(max(1, $router->aggregate_retention_months));

        return [
            'traffic_metrics' => TrafficMetric::where('router_id', $router->id)->where('recorded_at', '<', $rawCutoff)->delete(),
            'device_traffic_samples' => DeviceTrafficSample::where('router_id', $router->id)->where('recorded_at', '<', $rawCutoff)->delete(),
            'category_traffic_samples' => CategoryTrafficSample::where('router_id', $router->id)->where('recorded_at', '<', $rawCutoff)->delete(),
            'domain_activities' => DomainActivity::where('router_id', $router->id)->where('last_seen_at', '<', $rawCutoff)->delete(),
            'dns_bypass_events' => DnsBypassEvent::where('router_id', $router->id)->where('last_detected_at', '<', $rawCutoff)->delete(),
            'isp_link_checks' => IspLinkCheck::where('router_id', $router->id)->where('checked_at', '<', $rawCutoff)->delete(),
            'traffic_aggregates' => TrafficAggregate::where('router_id', $router->id)->where('bucket_start', '<', $aggCutoff)->delete(),
            'alert_events' => AlertEvent::where('router_id', $router->id)->where('created_at', '<', $aggCutoff)->delete(),
        ];
    }
}
