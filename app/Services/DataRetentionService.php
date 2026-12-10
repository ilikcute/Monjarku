<?php

namespace App\Services;

use App\Models\CategoryTrafficSample;
use App\Models\DeviceTrafficSample;
use App\Models\DomainActivity;
use App\Models\IspLinkCheck;
use App\Models\Router;
use App\Models\TrafficAggregate;
use App\Models\TrafficMetric;

class DataRetentionService
{
    /**
     * Aggregate raw traffic metrics into hourly and daily buckets (FR-11).
     */
    public function aggregate(Router $router): int
    {
        $upserted = 0;

        // Aggregate last 48 hours into hourly buckets (DB-agnostic PHP grouping for MySQL + SQLite portability).
        $rawMetrics = TrafficMetric::query()
            ->select(['interface_name', 'rx_bps', 'tx_bps', 'recorded_at'])
            ->where('router_id', $router->id)
            ->where('recorded_at', '>=', now()->subHours(48))
            ->orderBy('recorded_at')
            ->get();

        $hourlyGroups = $rawMetrics->groupBy(
            fn (TrafficMetric $m) => $m->interface_name.'|'.$m->recorded_at->copy()->startOfHour()->toDateTimeString()
        );

        foreach ($hourlyGroups as $key => $rows) {
            [$iface, $bucketStr] = explode('|', $key);
            $count = $rows->count();
            $avgRx = (int) round($rows->avg('rx_bps'));
            $avgTx = (int) round($rows->avg('tx_bps'));
            $intervalSec = max(1, $router->polling_interval_seconds);

            TrafficAggregate::updateOrCreate(
                [
                    'router_id' => $router->id,
                    'interface_name' => $iface,
                    'granularity' => 'hourly',
                    'bucket_start' => $bucketStr,
                ],
                [
                    'avg_rx_bps' => $avgRx,
                    'max_rx_bps' => (int) $rows->max('rx_bps'),
                    'avg_tx_bps' => $avgTx,
                    'max_tx_bps' => (int) $rows->max('tx_bps'),
                    'total_rx_bytes' => (int) round(($avgRx / 8) * $intervalSec * $count),
                    'total_tx_bytes' => (int) round(($avgTx / 8) * $intervalSec * $count),
                    'sample_count' => $count,
                ]
            );
            $upserted++;
        }

        // Roll hourly buckets from the past 14 days into daily buckets.
        $hourlyRows = TrafficAggregate::query()
            ->where('router_id', $router->id)
            ->where('granularity', 'hourly')
            ->where('bucket_start', '>=', now()->subDays(14))
            ->get();

        $dailyGroups = $hourlyRows->groupBy(
            fn (TrafficAggregate $a) => $a->interface_name.'|'.$a->bucket_start->copy()->startOfDay()->toDateTimeString()
        );

        foreach ($dailyGroups as $key => $rows) {
            [$iface, $bucketStr] = explode('|', $key);
            TrafficAggregate::updateOrCreate(
                [
                    'router_id' => $router->id,
                    'interface_name' => $iface,
                    'granularity' => 'daily',
                    'bucket_start' => $bucketStr,
                ],
                [
                    'avg_rx_bps' => (int) round($rows->avg('avg_rx_bps')),
                    'max_rx_bps' => (int) $rows->max('max_rx_bps'),
                    'avg_tx_bps' => (int) round($rows->avg('avg_tx_bps')),
                    'max_tx_bps' => (int) $rows->max('max_tx_bps'),
                    'total_rx_bytes' => (int) $rows->sum('total_rx_bytes'),
                    'total_tx_bytes' => (int) $rows->sum('total_tx_bytes'),
                    'sample_count' => (int) $rows->sum('sample_count'),
                ]
            );
            $upserted++;
        }

        return $upserted;
    }

    /**
     * Prune expired raw telemetry & domain activity (30 days) and aggregates (12 months) per FR-11.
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
            'isp_link_checks' => IspLinkCheck::where('router_id', $router->id)->where('checked_at', '<', $rawCutoff)->delete(),
            'traffic_aggregates' => TrafficAggregate::where('router_id', $router->id)->where('bucket_start', '<', $aggCutoff)->delete(),
        ];
    }
}
