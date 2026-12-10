<?php

namespace App\Services;

use App\Models\AlertEvent;
use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\IspLinkCheck;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Models\TrafficAggregate;
use App\Models\TrafficMetric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ReportService
{
    public function __construct(private readonly BandwidthCalculator $calculator) {}

    /**
     * Build a structured report payload for 1 router or a collection of routers (FR-19).
     *
     * @param  Router|Collection<int, Router>  $target
     * @return array<string, mixed>
     */
    public function build(Router|Collection $target, string $period = 'daily', ?string $from = null, ?string $to = null): array
    {
        $routers = $target instanceof Router ? collect([$target]) : $target;
        $routerIds = $routers->pluck('id')->all();
        $primary = $routers->first();
        $isMulti = $routers->count() > 1;
        $wanInterfaces = $routers->flatMap(fn (Router $r) => $r->wanInterfaces())->unique()->values()->all();
        $interval = max(1, (int) ($primary?->polling_interval_seconds ?? 60));

        [$start, $end, $label] = $this->resolveRange($period, $from, $to);

        $traffic = $this->buildTrafficAndHourlyPattern($routerIds, $wanInterfaces, $interval, $start, $end);
        $topUsers = $this->buildTopUsers($routerIds, $isMulti, $start, $end);
        $categories = $this->buildCategoryBreakdown($routerIds, $start, $end);
        $incidentSummary = $this->buildIncidents($routerIds, $start, $end);

        return [
            'router' => [
                'id' => $isMulti ? null : $primary?->id,
                'name' => $isMulti ? "Semua MikroTik ({$routers->count()} Router)" : ($primary?->name ?? '-'),
                'wan_interface' => $isMulti ? implode(', ', $wanInterfaces) : ($primary?->wan_interface ?? '-'),
                'wan_capacity_mbps' => (int) $routers->sum('wan_capacity_mbps'),
            ],
            'period' => $period,
            'period_label' => $label,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generated_at' => now()->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('d/m/Y H:i').' WIB',
            'summary' => [
                'total_download_bytes' => $traffic['total_download_bytes'],
                'total_upload_bytes' => $traffic['total_upload_bytes'],
                'total_bytes' => $traffic['total_download_bytes'] + $traffic['total_upload_bytes'],
                'total_download_formatted' => $this->calculator->formatBytes($traffic['total_download_bytes']),
                'total_upload_formatted' => $this->calculator->formatBytes($traffic['total_upload_bytes']),
                'total_formatted' => $this->calculator->formatBytes($traffic['total_download_bytes'] + $traffic['total_upload_bytes']),
                'peak_download_formatted' => $this->calculator->formatRate($traffic['peak_rx_bps']),
                'busiest_hour' => $traffic['busiest_hour'] ?? '-',
                'top_category' => $categories[0]['name'] ?? '-',
                'incident_count' => count($incidentSummary['incidents']),
                'isp_down_checks' => $incidentSummary['isp_down_checks'],
            ],
            'top_users' => $topUsers,
            'categories' => $categories,
            'hourly_pattern' => $traffic['hourly_pattern'],
            'incidents' => $incidentSummary['incidents'],
        ];
    }

    /**
     * Format a concise Telegram summary for scheduled daily/weekly reports (FR-19).
     *
     * @param  array<string, mixed>  $report
     */
    public function formatTelegramSummary(array $report): string
    {
        $topUser = $report['top_users'][0] ?? null;
        $topUserText = $topUser ? "{$topUser['name']} ({$topUser['total_formatted']})" : '-';

        return "📊 <b>Laporan NetWatch ({$report['period_label']})</b>\n"
            .'Router: '.e($report['router']['name'])."\n"
            ."Periode: {$report['from']} s/d {$report['to']}\n"
            ."Total Traffic: <b>{$report['summary']['total_formatted']}</b> (↓ {$report['summary']['total_download_formatted']} / ↑ {$report['summary']['total_upload_formatted']})\n"
            .'Top User: '.e($topUserText)."\n"
            .'Kategori Terbesar (Perkiraan): '.e($report['summary']['top_category'])."\n"
            ."Jam Tersibuk: <b>{$report['summary']['busiest_hour']}</b>\n"
            ."Insiden Alert: <b>{$report['summary']['incident_count']}</b>";
    }

    /**
     * @param  array<int, int>  $routerIds
     * @param  array<int, string>  $wanInterfaces
     * @return array{total_download_bytes: int, total_upload_bytes: int, peak_rx_bps: int, busiest_hour: ?string, hourly_pattern: array<int, array<string, mixed>>}
     */
    private function buildTrafficAndHourlyPattern(
        array $routerIds,
        array $wanInterfaces,
        int $interval,
        Carbon $start,
        Carbon $end,
    ): array {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        $aggregates = TrafficAggregate::query()
            ->whereIn('router_id', $routerIds)
            ->whereIn('interface_name', $wanInterfaces)
            ->where('granularity', 'hourly')
            ->whereBetween('bucket_start', [$start, $end])
            ->orderBy('bucket_start')
            ->get();

        $totalDownloadBytes = (int) $aggregates->sum('total_rx_bytes');
        $totalUploadBytes = (int) $aggregates->sum('total_tx_bytes');
        $peakRxBps = (int) ($aggregates->max('max_rx_bps') ?? 0);

        $hourlyTotals = [];
        for ($h = 0; $h < 24; $h++) {
            $hourlyTotals[$h] = ['hour' => $h, 'rx_bps_sum' => 0, 'tx_bps_sum' => 0, 'count' => 0];
        }

        if ($aggregates->isNotEmpty()) {
            foreach ($aggregates as $agg) {
                $h = (int) $agg->bucket_start->timezone($tz)->format('G');
                $hourlyTotals[$h]['rx_bps_sum'] += $agg->avg_rx_bps;
                $hourlyTotals[$h]['tx_bps_sum'] += $agg->avg_tx_bps;
                $hourlyTotals[$h]['count']++;
            }
        } else {
            // Fallback to raw traffic metrics when hourly aggregation hasn't run yet for today.
            $raw = TrafficMetric::query()
                ->whereIn('router_id', $routerIds)
                ->whereIn('interface_name', $wanInterfaces)
                ->whereBetween('recorded_at', [$start, $end])
                ->get();

            foreach ($raw as $metric) {
                $totalDownloadBytes += (int) round(($metric->rx_bps / 8) * $interval);
                $totalUploadBytes += (int) round(($metric->tx_bps / 8) * $interval);
                $peakRxBps = max($peakRxBps, $metric->rx_bps);
                $h = (int) $metric->recorded_at->timezone($tz)->format('G');
                $hourlyTotals[$h]['rx_bps_sum'] += $metric->rx_bps;
                $hourlyTotals[$h]['tx_bps_sum'] += $metric->tx_bps;
                $hourlyTotals[$h]['count']++;
            }
        }

        $hourlyPattern = [];
        $busiestHour = null;
        $busiestBps = -1;

        foreach ($hourlyTotals as $slot) {
            $avgRx = $slot['count'] > 0 ? (int) round($slot['rx_bps_sum'] / $slot['count']) : 0;
            $avgTx = $slot['count'] > 0 ? (int) round($slot['tx_bps_sum'] / $slot['count']) : 0;
            $total = $avgRx + $avgTx;
            $hourLabel = sprintf('%02d:00', $slot['hour']);

            $hourlyPattern[] = [
                'hour' => $hourLabel,
                'avg_rx_bps' => $avgRx,
                'avg_tx_bps' => $avgTx,
                'avg_total_bps' => $total,
            ];

            if ($total > $busiestBps) {
                $busiestBps = $total;
                $busiestHour = $hourLabel;
            }
        }

        return [
            'total_download_bytes' => $totalDownloadBytes,
            'total_upload_bytes' => $totalUploadBytes,
            'peak_rx_bps' => $peakRxBps,
            'busiest_hour' => $busiestHour,
            'hourly_pattern' => $hourlyPattern,
        ];
    }

    /**
     * @param  array<int, int>  $routerIds
     * @return array<int, array<string, mixed>>
     */
    private function buildTopUsers(array $routerIds, bool $isMulti, Carbon $start, Carbon $end): array
    {
        $deviceTotals = DeviceTrafficSample::query()
            ->selectRaw('device_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes')
            ->whereIn('router_id', $routerIds)
            ->whereBetween('recorded_at', [$start, $end])
            ->groupBy('device_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->limit(10)
            ->get();

        $devicesMap = Device::with('router:id,name')
            ->whereIn('id', $deviceTotals->pluck('device_id'))
            ->get()
            ->keyBy('id');

        $grandBytes = max(1, (int) $deviceTotals->sum(fn ($r) => (int) $r->rx_bytes + (int) $r->tx_bytes));

        return $deviceTotals->map(function ($row) use ($devicesMap, $grandBytes, $isMulti): array {
            /** @var Device|null $device */
            $device = $devicesMap->get($row->device_id);
            $rx = (int) $row->rx_bytes;
            $tx = (int) $row->tx_bytes;
            $total = $rx + $tx;
            $baseName = $device ? $device->displayName() : "Device #{$row->device_id}";

            return [
                'device_id' => $row->device_id,
                'router_name' => $device?->router?->name ?? '-',
                'name' => $isMulti && $device?->router ? "[{$device->router->name}] {$baseName}" : $baseName,
                'ip_address' => $device?->ip_address ?? '-',
                'download_bytes' => $rx,
                'upload_bytes' => $tx,
                'total_bytes' => $total,
                'download_formatted' => $this->calculator->formatBytes($rx),
                'upload_formatted' => $this->calculator->formatBytes($tx),
                'total_formatted' => $this->calculator->formatBytes($total),
                'percent' => round(($total / $grandBytes) * 100, 1),
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, int>  $routerIds
     * @return array<int, array<string, mixed>>
     */
    private function buildCategoryBreakdown(array $routerIds, Carbon $start, Carbon $end): array
    {
        $catTotals = CategoryTrafficSample::query()
            ->selectRaw('service_category_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes')
            ->whereIn('router_id', $routerIds)
            ->whereBetween('recorded_at', [$start, $end])
            ->groupBy('service_category_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->get();

        $catMap = ServiceCategory::whereIn('id', $catTotals->pluck('service_category_id'))->get()->keyBy('id');
        $grandBytes = max(1, (int) $catTotals->sum(fn ($r) => (int) $r->rx_bytes + (int) $r->tx_bytes));

        return $catTotals->map(function ($row) use ($catMap, $grandBytes): array {
            /** @var ServiceCategory|null $cat */
            $cat = $catMap->get($row->service_category_id);
            $total = (int) $row->rx_bytes + (int) $row->tx_bytes;

            return [
                'id' => $row->service_category_id,
                'name' => $cat?->name ?? 'Lainnya',
                'color' => $cat?->color ?? '#64748b',
                'total_bytes' => $total,
                'total_formatted' => $this->calculator->formatBytes($total),
                'percent' => round(($total / $grandBytes) * 100, 1),
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, int>  $routerIds
     * @return array{incidents: array<int, array<string, mixed>>, isp_down_checks: int}
     */
    private function buildIncidents(array $routerIds, Carbon $start, Carbon $end): array
    {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        /** @var Collection<int, AlertEvent> $alerts */
        $alerts = AlertEvent::query()
            ->with('router:id,name')
            ->whereIn('router_id', $routerIds)
            ->where('event_type', 'triggered')
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $ispDownCount = IspLinkCheck::query()
            ->whereIn('router_id', $routerIds)
            ->where('status', 'down')
            ->whereBetween('checked_at', [$start, $end])
            ->count();

        $incidents = [];
        foreach ($alerts as $event) {
            $incidents[] = [
                'time' => $event->created_at?->timezone($tz)->format('d/m/Y H:i'),
                'severity' => $event->severity,
                'title' => $event->title,
                'value' => $event->current_value ?? '-',
                'message' => $event->message,
            ];
        }

        return [
            'incidents' => $incidents,
            'isp_down_checks' => $ispDownCount,
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function resolveRange(string $period, ?string $from, ?string $to): array
    {
        return match ($period) {
            'weekly' => [now()->subDays(7)->startOfDay(), now()->endOfDay(), 'Mingguan (7 Hari Terakhir)'],
            'custom' => [
                $from ? Carbon::parse($from)->startOfDay() : now()->subDays(1)->startOfDay(),
                $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay(),
                'Rentang Kustom',
            ],
            default => [now()->subDay()->startOfDay(), now()->endOfDay(), 'Harian (24 Jam Terakhir)'],
        };
    }
}
