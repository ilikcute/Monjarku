<?php

namespace App\Services;

use App\Models\AlertEvent;
use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\DomainActivity;
use App\Models\IspLinkCheck;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Models\TrafficAggregate;
use App\Models\TrafficMetric;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReportService
{
    /** @var array<int, string> */
    private const NON_WORK_SLUGS = ['game-online', 'sosmed', 'streaming', 'streaming-video', 'download-besar'];

    /** @var array<int, string> */
    private const ENTERTAINMENT_SLUGS = ['game-online', 'sosmed', 'streaming', 'streaming-video'];

    private const WORK_HOUR_START = 8;

    private const WORK_HOUR_END = 17;

    public function __construct(private readonly BandwidthCalculator $calculator) {}

    /**
     * Build a structured report payload with policy analytics for 1 router or a collection of routers (FR-19).
     *
     * @param  Router|Collection<int, Router>  $target
     * @return array<string, mixed>
     */
    public function build(Router|Collection $target, string $period = 'daily', ?string $from = null, ?string $to = null): array
    {
        $routers = $target instanceof Router ? collect([$target]) : $target->values();
        $routerIds = $routers->pluck('id')->all();
        $primary = $routers->first();
        $isMulti = $routers->count() > 1;
        $wanInterfaces = $routers->flatMap(fn (Router $r) => $r->wanInterfaces())->unique()->values()->all();
        $interval = max(1, (int) ($primary?->polling_interval_seconds ?? 60));
        $totalCapacityMbps = max(1, (int) $routers->sum('wan_capacity_mbps'));

        [$start, $end, $label] = $this->resolveRange($period, $from, $to);

        $categoryMeta = ServiceCategory::all()->keyBy('id');
        $traffic = $this->buildTrafficAndHourlyPattern($routers, $interval, $start, $end);
        $categoryAnalysis = $this->buildCategoryAndWorkHours($routers, $categoryMeta, $traffic['hourly_pattern'], $start, $end);
        $categories = $categoryAnalysis['categories'];
        $workHours = $categoryAnalysis['work_hours'];
        $ispStats = $this->buildIspStats($routerIds, $start, $end);
        $incidentSummary = $this->buildIncidents($routerIds, $start, $end);
        $topDomains = $this->buildTopDomains($routerIds, $categoryMeta, $start, $end);
        $deviceAnalytics = $this->buildDeviceAnalytics($routerIds, $isMulti, $categoryMeta, $start, $end);
        $duplicateIps = $this->duplicateIpAudit();
        $routerComparison = $this->buildRouterComparison(
            $routers,
            $traffic['by_router'],
            $categoryAnalysis['by_router'],
            $deviceAnalytics['active_by_router'],
            $start,
            $end,
        );

        $capacitySummary = $this->evaluateCapacity($traffic['peak_rx_bps'], $traffic['p95_rx_bps'], $totalCapacityMbps);
        $productivitySummary = $this->evaluateProductivity($categories);
        $summary = $this->assembleSummary(
            $traffic,
            $categories,
            $ispStats,
            $incidentSummary,
            $capacitySummary,
            $productivitySummary,
            $deviceAnalytics,
            count($duplicateIps),
        );

        $policyRecommendations = $this->buildPolicyRecommendations(
            $summary,
            $workHours,
            $deviceAnalytics['top_users'],
            $deviceAnalytics['policy_candidates'],
            $totalCapacityMbps,
        );

        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        return [
            'router' => [
                'id' => $isMulti ? null : $primary?->id,
                'name' => $isMulti ? "Semua MikroTik ({$routers->count()} Router)" : ($primary?->name ?? '-'),
                'wan_interface' => $isMulti ? implode(', ', $wanInterfaces) : ($primary?->wan_interface ?? '-'),
                'wan_capacity_mbps' => (int) $routers->sum('wan_capacity_mbps'),
                'is_multi' => $isMulti,
            ],
            'period' => $period,
            'period_label' => $label,
            'from' => $start->copy()->timezone($tz)->toDateString(),
            'to' => $end->copy()->timezone($tz)->toDateString(),
            'generated_at' => now()->timezone($tz)->format('d/m/Y H:i').' WIB',
            'summary' => $summary,
            'work_hours_analysis' => $workHours,
            'policy_recommendations' => $policyRecommendations,
            'policy_candidates' => $deviceAnalytics['policy_candidates'],
            'duplicate_ips' => $duplicateIps,
            'top_domains' => $topDomains,
            'router_comparison' => $routerComparison,
            'top_users' => $deviceAnalytics['top_users'],
            'categories' => $categories,
            'hourly_pattern' => $traffic['hourly_pattern'],
            'incidents' => $incidentSummary['incidents'],
        ];
    }

    /**
     * Audit IP addresses that have active MikroTik config registrations on more than 1 active router.
     *
     * @return array<int, array<string, mixed>>
     */
    public function duplicateIpAudit(): array
    {
        $activeRouterIds = Router::query()->where('is_active', true)->pluck('id')->all();
        if (count($activeRouterIds) < 2) {
            return [];
        }

        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        /** @var Collection<int, Device> $registered */
        $registered = Device::query()
            ->with('router:id,name,host')
            ->whereIn('router_id', $activeRouterIds)
            ->where(function ($q) {
                $q->where('is_internet_allowed', true)
                    ->orWhere('is_blocked', true)
                    ->orWhere('access_profile', '!=', Device::PROFILE_NORMAL)
                    ->orWhereNotNull('simple_queue_group')
                    ->orWhereNotNull('queue_name');
            })
            ->orderBy('ip_address')
            ->orderBy('router_id')
            ->get();

        $duplicates = [];
        foreach ($registered->groupBy('ip_address') as $ip => $group) {
            if ($group->pluck('router_id')->unique()->count() < 2) {
                continue;
            }

            $scored = $group->map(function (Device $d): array {
                $score = ($d->is_internet_allowed ? 40 : 0)
                    + (filled($d->simple_queue_group) ? 25 : 0)
                    + ($d->is_online ? 20 : 0)
                    + ($d->is_protected ? 10 : 0);

                return [
                    'device' => $d,
                    'score' => $score,
                    'seen_ts' => $d->last_seen_at?->getTimestamp() ?? 0,
                ];
            })->sort(fn (array $a, array $b) => [$b['score'], $b['seen_ts'], $a['device']->router_id] <=> [$a['score'], $a['seen_ts'], $b['device']->router_id])->values();

            /** @var Device $primaryDevice */
            $primaryDevice = $scored[0]['device'];
            $allowedCount = $group->where('is_internet_allowed', true)->count();
            $hasProfileMismatch = $group->pluck('access_profile')->unique()->count() > 1;
            $severity = ($allowedCount >= 2 || $hasProfileMismatch) ? 'high' : 'medium';

            $entries = $scored->map(function (array $item, int $idx) use ($tz): array {
                /** @var Device $d */
                $d = $item['device'];
                $hasManualQueue = filled($d->simple_queue_group)
                    || (filled($d->queue_name) && ! str_starts_with(strtolower((string) $d->queue_name), 'netwatch-'));

                return [
                    'device_id' => $d->id,
                    'router_id' => $d->router_id,
                    'router_name' => $d->router?->name ?? '-',
                    'display_name' => $d->displayName(),
                    'is_online' => (bool) $d->is_online,
                    'is_protected' => (bool) $d->is_protected,
                    'is_internet_allowed' => (bool) $d->is_internet_allowed,
                    'access_profile' => $d->access_profile ?: Device::PROFILE_NORMAL,
                    'access_profile_label' => $d->accessProfileLabel(),
                    'is_blocked' => (bool) $d->is_blocked,
                    'simple_queue_group' => $d->simple_queue_group,
                    'queue_name' => $d->queue_name,
                    'has_manual_queue' => $hasManualQueue,
                    'tags' => $d->routerRegistrationTags(),
                    'last_seen_at' => $d->last_seen_at?->timezone($tz)->format('H:i, d M Y') ?? '-',
                    'is_recommended_primary' => $idx === 0,
                ];
            })->all();

            $conflictSummary = $allowedCount >= 2
                ? 'Whitelist ALLOWED-INTERNET ganda di '.$allowedCount.' router'
                : ($hasProfileMismatch
                    ? 'Profil akses tidak konsisten antar router'
                    : 'Entri pembatasan/queue tercatat di '.$group->count().' router');

            $duplicates[] = [
                'ip_address' => (string) $ip,
                'router_count' => $group->pluck('router_id')->unique()->count(),
                'severity' => $severity,
                'conflict_summary' => $conflictSummary,
                'recommended_router_name' => $primaryDevice->router?->name ?? '-',
                'entries' => $entries,
            ];
        }

        usort($duplicates, fn (array $a, array $b) => [($b['severity'] === 'high' ? 1 : 0), $b['router_count'], ip2long($a['ip_address']) ?: 0]
            <=> [($a['severity'] === 'high' ? 1 : 0), $a['router_count'], ip2long($b['ip_address']) ?: 0]);

        return $duplicates;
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
        $nonWorkPct = $report['summary']['non_work_percent'] ?? 0;
        $utilPct = $report['summary']['peak_utilization_percent'] ?? 0;
        $candidateCount = count($report['policy_candidates'] ?? []);

        return "📊 <b>Laporan NetWatch ({$report['period_label']})</b>\n"
            .'Router: '.e($report['router']['name'])."\n"
            ."Periode: {$report['from']} s/d {$report['to']}\n"
            ."Total Traffic: <b>{$report['summary']['total_formatted']}</b> (↓ {$report['summary']['total_download_formatted']} / ↑ {$report['summary']['total_upload_formatted']})\n"
            ."Puncak WAN: <b>{$report['summary']['peak_download_formatted']}</b> ({$utilPct}% kapasitas) • Jam sibuk: <b>{$report['summary']['busiest_hour']}</b>\n"
            ."Trafik Non-Kerja: <b>{$nonWorkPct}%</b> • Kandidat Kebijakan: <b>{$candidateCount} perangkat</b>\n"
            .'Top User: '.e($topUserText)."\n"
            .'Kategori Terbesar: '.e($report['summary']['top_category'])."\n"
            ."Insiden Alert: <b>{$report['summary']['incident_count']}</b>";
    }

    /**
     * @param  array<int, int>  $routerIds
     * @param  array<int, string>  $wanInterfaces
     * @return array{total_download_bytes: int, total_upload_bytes: int, peak_rx_bps: int, avg_rx_bps: int, p95_rx_bps: int, busiest_hour: ?string, hourly_pattern: array<int, array<string, mixed>>}
     */
    /**
     * Single-pass WAN traffic & hourly pattern aggregation returning both overall and per-router totals.
     *
     * @param  Collection<int, Router>  $routers
     * @return array<string, mixed>
     */
    private function buildTrafficAndHourlyPattern(
        Collection $routers,
        int $defaultInterval,
        Carbon $start,
        Carbon $end,
    ): array {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');
        $routerIds = $routers->pluck('id')->all();
        $wanInterfaces = $routers->flatMap(fn (Router $r) => $r->wanInterfaces())->unique()->values()->all();

        $wanMap = [];
        $intervalMap = [];
        $byRouter = [];
        foreach ($routers as $router) {
            $wanMap[$router->id] = array_fill_keys($router->wanInterfaces(), true);
            $intervalMap[$router->id] = max(1, (int) ($router->polling_interval_seconds ?: $defaultInterval));
            $byRouter[$router->id] = [
                'total_download_bytes' => 0,
                'total_upload_bytes' => 0,
                'peak_rx_bps' => 0,
            ];
        }

        $aggregates = TrafficAggregate::query()
            ->select(['router_id', 'interface_name', 'bucket_start', 'avg_rx_bps', 'avg_tx_bps', 'max_rx_bps', 'total_rx_bytes', 'total_tx_bytes'])
            ->whereIn('router_id', $routerIds)
            ->whereIn('interface_name', $wanInterfaces)
            ->where('granularity', 'hourly')
            ->whereBetween('bucket_start', [$start, $end])
            ->orderBy('bucket_start')
            ->toBase()
            ->get();

        $totalDownloadBytes = 0;
        $totalUploadBytes = 0;
        $peakRxBps = 0;

        $hourlyTotals = [];
        for ($h = 0; $h < 24; $h++) {
            $hourlyTotals[$h] = ['hour' => $h, 'rx_bps_sum' => 0, 'tx_bps_sum' => 0, 'count' => 0];
        }

        $rxRateSamples = [];

        if ($aggregates->isNotEmpty()) {
            $byBucketRx = [];
            $byBucketTx = [];
            $peakByBucket = [];
            $routerBucketPeak = [];
            foreach ($aggregates as $agg) {
                $rid = (int) $agg->router_id;
                if (! isset($wanMap[$rid][(string) $agg->interface_name])) {
                    continue;
                }

                $rxBytes = (int) $agg->total_rx_bytes;
                $txBytes = (int) $agg->total_tx_bytes;
                $avgRx = (int) $agg->avg_rx_bps;
                $avgTx = (int) $agg->avg_tx_bps;
                $maxRx = (int) $agg->max_rx_bps;

                $totalDownloadBytes += $rxBytes;
                $totalUploadBytes += $txBytes;
                $byRouter[$rid]['total_download_bytes'] += $rxBytes;
                $byRouter[$rid]['total_upload_bytes'] += $txBytes;

                $ts = Carbon::parse((string) $agg->bucket_start, config('app.timezone', 'UTC'))->timezone($tz);
                $bucketKey = $ts->format('Y-m-d H:00');
                $byBucketRx[$bucketKey] = ($byBucketRx[$bucketKey] ?? 0) + $avgRx;
                $byBucketTx[$bucketKey] = ($byBucketTx[$bucketKey] ?? 0) + $avgTx;
                $peakByBucket[$bucketKey] = ($peakByBucket[$bucketKey] ?? 0) + $maxRx;
                $routerBucketPeak[$rid][$bucketKey] = ($routerBucketPeak[$rid][$bucketKey] ?? 0) + $maxRx;
            }
            foreach ($byBucketRx as $bucketKey => $sumRx) {
                $h = (int) substr($bucketKey, 11, 2);
                $hourlyTotals[$h]['rx_bps_sum'] += $sumRx;
                $hourlyTotals[$h]['tx_bps_sum'] += $byBucketTx[$bucketKey] ?? 0;
                $hourlyTotals[$h]['count']++;
            }
            $rxRateSamples = array_values($byBucketRx);
            if ($peakByBucket !== []) {
                $peakRxBps = (int) max($peakByBucket);
            }
            foreach ($routerBucketPeak as $rid => $peaks) {
                $byRouter[$rid]['peak_rx_bps'] = $peaks !== [] ? (int) max($peaks) : 0;
            }
        } else {
            // Fallback to raw traffic metrics when hourly aggregation hasn't run yet for today.
            $raw = TrafficMetric::query()
                ->select(['router_id', 'interface_name', 'recorded_at', 'rx_bps', 'tx_bps'])
                ->whereIn('router_id', $routerIds)
                ->whereIn('interface_name', $wanInterfaces)
                ->whereBetween('recorded_at', [$start, $end])
                ->toBase()
                ->get();

            $byMinuteRx = [];
            $byMinuteTx = [];
            $routerMinuteRx = [];
            foreach ($raw as $metric) {
                $rid = (int) $metric->router_id;
                if (! isset($wanMap[$rid][(string) $metric->interface_name])) {
                    continue;
                }

                $rx = (int) $metric->rx_bps;
                $tx = (int) $metric->tx_bps;
                $rInterval = $intervalMap[$rid] ?? $defaultInterval;
                $dlBytes = (int) round(($rx / 8) * $rInterval);
                $ulBytes = (int) round(($tx / 8) * $rInterval);

                $totalDownloadBytes += $dlBytes;
                $totalUploadBytes += $ulBytes;
                $byRouter[$rid]['total_download_bytes'] += $dlBytes;
                $byRouter[$rid]['total_upload_bytes'] += $ulBytes;

                $ts = Carbon::parse((string) $metric->recorded_at, config('app.timezone', 'UTC'))->timezone($tz);
                $minKey = $ts->format('Y-m-d H:i');
                $byMinuteRx[$minKey] = ($byMinuteRx[$minKey] ?? 0) + $rx;
                $byMinuteTx[$minKey] = ($byMinuteTx[$minKey] ?? 0) + $tx;
                $routerMinuteRx[$rid][$minKey] = ($routerMinuteRx[$rid][$minKey] ?? 0) + $rx;
            }
            foreach ($byMinuteRx as $minKey => $sumRx) {
                $h = (int) substr($minKey, 11, 2);
                $hourlyTotals[$h]['rx_bps_sum'] += $sumRx;
                $hourlyTotals[$h]['tx_bps_sum'] += $byMinuteTx[$minKey] ?? 0;
                $hourlyTotals[$h]['count']++;
            }
            if ($byMinuteRx !== []) {
                $rxRateSamples = array_values($byMinuteRx);
                $peakRxBps = (int) max($rxRateSamples);
            }
            foreach ($routerMinuteRx as $rid => $peaks) {
                $byRouter[$rid]['peak_rx_bps'] = $peaks !== [] ? (int) max($peaks) : 0;
            }
        }

        $avgRxBps = $rxRateSamples !== [] ? (int) round(array_sum($rxRateSamples) / count($rxRateSamples)) : 0;
        $p95RxBps = $this->calculatePercentile($rxRateSamples, 95);

        $hourlyPattern = [];
        $busiestHour = null;
        $busiestBps = -1;

        $primaryRouter = $routers->first();
        $workStartHour = (int) substr((string) ($primaryRouter?->work_hours_start ?: '08:00'), 0, 2);
        $workEndHour = (int) substr((string) ($primaryRouter?->work_hours_end ?: '17:00'), 0, 2);

        foreach ($hourlyTotals as $slot) {
            $avgRx = $slot['count'] > 0 ? (int) round($slot['rx_bps_sum'] / $slot['count']) : 0;
            $avgTx = $slot['count'] > 0 ? (int) round($slot['tx_bps_sum'] / $slot['count']) : 0;
            $total = $avgRx + $avgTx;
            $hourLabel = sprintf('%02d:00', $slot['hour']);
            $isWorkSlot = $workStartHour <= $workEndHour
                ? ($slot['hour'] >= $workStartHour && $slot['hour'] < $workEndHour)
                : ($slot['hour'] >= $workStartHour || $slot['hour'] < $workEndHour);

            $hourlyPattern[] = [
                'hour' => $hourLabel,
                'hour_num' => $slot['hour'],
                'is_work_hour' => $isWorkSlot,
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
            'avg_rx_bps' => $avgRxBps,
            'p95_rx_bps' => $p95RxBps,
            'busiest_hour' => $busiestHour,
            'hourly_pattern' => $hourlyPattern,
            'by_router' => $byRouter,
        ];
    }

    /**
     * Single-pass category breakdown, per-router non-work totals, and configured work-hours analysis.
     *
     * @param  Collection<int, Router>  $routers
     * @param  Collection<int, ServiceCategory>  $categoryMeta
     * @param  array<int, array<string, mixed>>  $hourlyPattern
     * @return array{categories: array<int, array<string, mixed>>, work_hours: array<string, mixed>, by_router: array<int, array{total: int, non_work: int}>}
     */
    private function buildCategoryAndWorkHours(
        Collection $routers,
        Collection $categoryMeta,
        array $hourlyPattern,
        Carbon $start,
        Carbon $end,
    ): array {
        $routerIds = $routers->pluck('id')->all();
        $routersById = $routers->keyBy('id');
        $dbTz = config('app.timezone', 'UTC');
        $nonWorkCatIds = $categoryMeta
            ->filter(fn (ServiceCategory $c) => in_array($c->slug, self::NON_WORK_SLUGS, true))
            ->keys()
            ->all();
        $nonWorkLookup = array_fill_keys($nonWorkCatIds, true);

        $workTotalBytes = 0;
        $workNonWorkBytes = 0;
        $offTotalBytes = 0;
        $offNonWorkBytes = 0;
        $catTotals = [];
        $catByRouter = [];

        // Aggregate in SQL by hourly UTC bucket so 1 query serves category breakdown, router comparison, and work-hours analysis.
        $driver = DB::connection()->getDriverName();
        $hourExpr = match ($driver) {
            'sqlite' => "strftime('%Y-%m-%d %H:00:00', recorded_at)",
            'pgsql' => "to_char(recorded_at, 'YYYY-MM-DD HH24:00:00')",
            default => "DATE_FORMAT(recorded_at, '%Y-%m-%d %H:00:00')",
        };

        $bucketedSamples = CategoryTrafficSample::query()
            ->selectRaw("router_id, service_category_id, {$hourExpr} as hour_bucket, SUM(rx_bytes_delta + tx_bytes_delta) as total_bytes")
            ->whereIn('router_id', $routerIds)
            ->whereBetween('recorded_at', [$start, $end])
            ->groupByRaw("router_id, service_category_id, {$hourExpr}")
            ->toBase()
            ->get();

        $bucketTimeCache = [];
        foreach ($bucketedSamples as $sample) {
            $bytes = (int) $sample->total_bytes;
            if ($bytes <= 0) {
                continue;
            }

            $rid = (int) $sample->router_id;
            $catId = (int) $sample->service_category_id;
            $isNonWorkCat = isset($nonWorkLookup[$catId]);

            $catTotals[$catId] = ($catTotals[$catId] ?? 0) + $bytes;
            $catByRouter[$rid]['total'] = ($catByRouter[$rid]['total'] ?? 0) + $bytes;
            if ($isNonWorkCat) {
                $catByRouter[$rid]['non_work'] = ($catByRouter[$rid]['non_work'] ?? 0) + $bytes;
            }

            $bucketStr = (string) $sample->hour_bucket;
            $bucketTime = $bucketTimeCache[$bucketStr] ??= Carbon::parse($bucketStr, $dbTz);
            /** @var Router|null $router */
            $router = $routersById->get($rid);
            $isWorkHour = $router
                ? $router->isWithinWorkHours($bucketTime)
                : ((int) $bucketTime->copy()->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('G') >= self::WORK_HOUR_START
                    && (int) $bucketTime->copy()->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('G') < self::WORK_HOUR_END);

            if ($isWorkHour) {
                $workTotalBytes += $bytes;
                if ($isNonWorkCat) {
                    $workNonWorkBytes += $bytes;
                }
            } else {
                $offTotalBytes += $bytes;
                if ($isNonWorkCat) {
                    $offNonWorkBytes += $bytes;
                }
            }
        }

        arsort($catTotals);
        $grandBytes = max(1, array_sum($catTotals));
        $categories = [];
        foreach ($catTotals as $catId => $total) {
            /** @var ServiceCategory|null $cat */
            $cat = $categoryMeta->get($catId);
            $slug = (string) ($cat?->slug ?? 'lainnya');
            $categories[] = [
                'id' => $catId,
                'slug' => $slug,
                'name' => $cat?->name ?? 'Lainnya',
                'color' => $cat?->color ?? '#64748b',
                'is_non_work' => in_array($slug, self::NON_WORK_SLUGS, true),
                'total_bytes' => $total,
                'total_formatted' => $this->calculator->formatBytes($total),
                'percent' => round(($total / $grandBytes) * 100, 1),
            ];
        }

        $workHourRates = array_values(array_filter(
            array_map(fn (array $h) => $h['is_work_hour'] && $h['avg_rx_bps'] > 0 ? (int) $h['avg_rx_bps'] : null, $hourlyPattern)
        ));
        $offHourRates = array_values(array_filter(
            array_map(fn (array $h) => ! $h['is_work_hour'] && $h['avg_rx_bps'] > 0 ? (int) $h['avg_rx_bps'] : null, $hourlyPattern)
        ));

        $workAvgDownBps = $workHourRates !== [] ? (int) round(array_sum($workHourRates) / count($workHourRates)) : 0;
        $offAvgDownBps = $offHourRates !== [] ? (int) round(array_sum($offHourRates) / count($offHourRates)) : 0;

        $primaryRouter = $routers->first();
        $workStartLabel = $primaryRouter?->work_hours_start ?: sprintf('%02d:00', self::WORK_HOUR_START);
        $workEndLabel = $primaryRouter?->work_hours_end ?: sprintf('%02d:00', self::WORK_HOUR_END);

        return [
            'categories' => $categories,
            'by_router' => $catByRouter,
            'work_hours' => [
                'work_hours_label' => "{$workStartLabel} – {$workEndLabel} WIB",
                'work_hours_avg_down_formatted' => $this->calculator->formatRate($workAvgDownBps),
                'off_hours_avg_down_formatted' => $this->calculator->formatRate($offAvgDownBps),
                'work_hours_total_bytes' => $workTotalBytes,
                'work_hours_total_formatted' => $this->calculator->formatBytes($workTotalBytes),
                'work_hours_non_work_bytes' => $workNonWorkBytes,
                'work_hours_non_work_formatted' => $this->calculator->formatBytes($workNonWorkBytes),
                'work_hours_non_work_percent' => $workTotalBytes > 0 ? round(($workNonWorkBytes / $workTotalBytes) * 100, 1) : 0.0,
                'off_hours_total_bytes' => $offTotalBytes,
                'off_hours_total_formatted' => $this->calculator->formatBytes($offTotalBytes),
                'off_hours_non_work_bytes' => $offNonWorkBytes,
                'off_hours_non_work_formatted' => $this->calculator->formatBytes($offNonWorkBytes),
                'off_hours_non_work_percent' => $offTotalBytes > 0 ? round(($offNonWorkBytes / $offTotalBytes) * 100, 1) : 0.0,
            ],
        ];
    }

    /**
     * Build Top 15 accessed domains for whitelist/blacklist policy decisions.
     *
     * @param  array<int, int>  $routerIds
     * @param  Collection<int, ServiceCategory>  $categoryMeta
     * @return array<int, array<string, mixed>>
     */
    private function buildTopDomains(array $routerIds, Collection $categoryMeta, Carbon $start, Carbon $end): array
    {
        $rows = DomainActivity::query()
            ->selectRaw('domain, MAX(service_category_id) as service_category_id, COUNT(*) as session_count, COUNT(DISTINCT device_id) as device_count, SUM(rx_bytes + tx_bytes) as total_bytes')
            ->whereIn('router_id', $routerIds)
            ->whereBetween('last_seen_at', [$start, $end])
            ->whereNotNull('domain')
            ->where('domain', '!=', '')
            ->groupBy('domain')
            ->orderByDesc('total_bytes')
            ->limit(15)
            ->get();

        $grandBytes = max(1, (int) $rows->sum(fn ($r) => (int) $r->total_bytes));

        return $rows->map(function ($row) use ($categoryMeta, $grandBytes): array {
            /** @var ServiceCategory|null $cat */
            $cat = $categoryMeta->get($row->service_category_id);
            $domain = (string) $row->domain;
            $isUnmonitored = str_starts_with($domain, '(') || str_contains(strtolower($domain), 'tidak terpantau');
            $slug = (string) ($cat?->slug ?? 'lainnya');
            $isNonWork = $isUnmonitored || in_array($slug, self::NON_WORK_SLUGS, true);
            $isEntertainment = in_array($slug, self::ENTERTAINMENT_SLUGS, true);
            $total = (int) $row->total_bytes;

            $hint = $isUnmonitored
                ? 'Audit Bypass DNS / IP Langsung'
                : ($isEntertainment
                    ? 'Kandidat Blokir (Pola A/B)'
                    : ($isNonWork ? 'Pantau / Batasi Bandwidth' : 'Kerja / Pertahankan'));

            return [
                'domain' => $domain,
                'category_name' => $isUnmonitored ? 'Tidak Terpantau (Bypass/IP)' : ($cat?->name ?? 'Lainnya / Kerja'),
                'category_color' => $isUnmonitored ? '#f59e0b' : ($cat?->color ?? '#10b981'),
                'is_non_work' => $isNonWork,
                'is_unmonitored' => $isUnmonitored,
                'device_count' => (int) $row->device_count,
                'session_count' => (int) $row->session_count,
                'total_bytes' => $total,
                'total_formatted' => $this->calculator->formatBytes($total),
                'percent' => round(($total / $grandBytes) * 100, 1),
                'policy_hint' => $hint,
            ];
        })->values()->all();
    }

    /**
     * Build Top 10 Users and Actionable Policy Candidates per device.
     *
     * @param  array<int, int>  $routerIds
     * @param  Collection<int, ServiceCategory>  $categoryMeta
     * @return array{top_users: array<int, array<string, mixed>>, policy_candidates: array<int, array<string, mixed>>, active_devices_count: int, restricted_devices_count: int, dns_bypass_count: int}
     */
    private function buildDeviceAnalytics(
        array $routerIds,
        bool $isMulti,
        Collection $categoryMeta,
        Carbon $start,
        Carbon $end,
    ): array {
        $allDeviceTotals = DeviceTrafficSample::query()
            ->selectRaw('router_id, device_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes')
            ->whereIn('router_id', $routerIds)
            ->whereBetween('recorded_at', [$start, $end])
            ->groupBy('router_id', 'device_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->get();

        $routerTrafficTotals = [];
        $activeByRouter = [];
        foreach ($allDeviceTotals as $row) {
            $rid = (int) $row->router_id;
            $routerTrafficTotals[$rid] = ($routerTrafficTotals[$rid] ?? 0) + (int) $row->rx_bytes + (int) $row->tx_bytes;
            $activeByRouter[$rid] = ($activeByRouter[$rid] ?? 0) + 1;
        }

        // Entertainment & non-work domain bytes per device
        $entertainmentCatIds = $categoryMeta
            ->filter(fn (ServiceCategory $c) => in_array($c->slug, self::ENTERTAINMENT_SLUGS, true))
            ->keys()
            ->all();
        $nonWorkCatIds = $categoryMeta
            ->filter(fn (ServiceCategory $c) => in_array($c->slug, self::NON_WORK_SLUGS, true))
            ->keys()
            ->all();

        $domainByDevice = [];
        $activities = DomainActivity::query()
            ->selectRaw('device_id, domain, MAX(service_category_id) as service_category_id, SUM(rx_bytes + tx_bytes) as total_bytes')
            ->whereIn('router_id', $routerIds)
            ->whereBetween('last_seen_at', [$start, $end])
            ->groupBy('device_id', 'domain')
            ->orderByDesc('total_bytes')
            ->get();

        $entLookup = array_fill_keys($entertainmentCatIds, true);
        $nwLookup = array_fill_keys($nonWorkCatIds, true);

        foreach ($activities as $act) {
            $did = (int) $act->device_id;
            $bytes = (int) $act->total_bytes;
            $domainByDevice[$did]['domain_total'] = ($domainByDevice[$did]['domain_total'] ?? 0) + $bytes;
            if (isset($nwLookup[$act->service_category_id])) {
                $domainByDevice[$did]['non_work_bytes'] = ($domainByDevice[$did]['non_work_bytes'] ?? 0) + $bytes;
            }
            if (isset($entLookup[$act->service_category_id])) {
                $domainByDevice[$did]['entertainment_bytes'] = ($domainByDevice[$did]['entertainment_bytes'] ?? 0) + $bytes;
                if (count($domainByDevice[$did]['top_domains'] ?? []) < 3 && $act->domain) {
                    $domainByDevice[$did]['top_domains'][] = (string) $act->domain;
                }
            }
        }

        // DNS bypass events per device
        $bypassRows = DnsBypassEvent::query()
            ->selectRaw('device_id, SUM(hit_count) as hits')
            ->whereIn('router_id', $routerIds)
            ->whereBetween('last_detected_at', [$start, $end])
            ->whereNotNull('device_id')
            ->groupBy('device_id')
            ->get();

        $bypassByDevice = [];
        $totalDnsBypass = (int) DnsBypassEvent::query()
            ->whereIn('router_id', $routerIds)
            ->whereBetween('last_detected_at', [$start, $end])
            ->sum('hit_count');

        foreach ($bypassRows as $b) {
            $bypassByDevice[(int) $b->device_id] = (int) $b->hits;
        }

        $candidateDeviceIds = collect()
            ->merge($allDeviceTotals->pluck('device_id'))
            ->merge(array_keys($domainByDevice))
            ->merge(array_keys($bypassByDevice))
            ->unique()
            ->values()
            ->all();

        $devicesMap = Device::with('router:id,name')
            ->whereIn('id', $candidateDeviceIds)
            ->get()
            ->keyBy('id');

        $restrictedCount = Device::query()
            ->whereIn('router_id', $routerIds)
            ->where(function ($q) {
                $q->where('access_profile', '!=', Device::PROFILE_NORMAL)
                    ->orWhere('is_blocked', true);
            })
            ->count();

        // Build Top 10 Users
        $topTenRows = $allDeviceTotals->take(10);
        $grandTopBytes = max(1, (int) $allDeviceTotals->sum(fn ($r) => (int) $r->rx_bytes + (int) $r->tx_bytes));

        $topUsers = $topTenRows->map(function ($row) use ($devicesMap, $grandTopBytes, $isMulti, $domainByDevice): array {
            /** @var Device|null $device */
            $device = $devicesMap->get($row->device_id);
            $rx = (int) $row->rx_bytes;
            $tx = (int) $row->tx_bytes;
            $total = $rx + $tx;
            $baseName = $device ? $device->displayName() : "Device #{$row->device_id}";
            $nwBytes = (int) ($domainByDevice[$row->device_id]['non_work_bytes'] ?? 0);
            $nwDenom = max($total, (int) ($domainByDevice[$row->device_id]['domain_total'] ?? 0), 1);

            return [
                'device_id' => $row->device_id,
                'router_name' => $device?->router?->name ?? '-',
                'name' => $isMulti && $device?->router ? "[{$device->router->name}] {$baseName}" : $baseName,
                'ip_address' => $device?->ip_address ?? '-',
                'access_profile' => $device?->access_profile ?: Device::PROFILE_NORMAL,
                'access_profile_label' => $device ? $device->accessProfileLabel() : 'Normal',
                'is_blocked' => (bool) ($device?->is_blocked ?? false),
                'bandwidth_limit_down' => $device?->bandwidth_limit_down,
                'download_bytes' => $rx,
                'upload_bytes' => $tx,
                'total_bytes' => $total,
                'download_formatted' => $this->calculator->formatBytes($rx),
                'upload_formatted' => $this->calculator->formatBytes($tx),
                'total_formatted' => $this->calculator->formatBytes($total),
                'non_work_formatted' => $this->calculator->formatBytes($nwBytes),
                'non_work_percent' => min(100.0, round(($nwBytes / $nwDenom) * 100, 1)),
                'percent' => round(($total / $grandTopBytes) * 100, 1),
            ];
        })->values()->all();

        // Build Policy Candidates
        $deviceTotalsById = $allDeviceTotals->keyBy('device_id');
        $candidates = [];

        foreach ($candidateDeviceIds as $did) {
            /** @var Device|null $device */
            $device = $devicesMap->get($did);
            if (! $device) {
                continue;
            }

            $sampleRow = $deviceTotalsById->get($did);
            $totalBytes = $sampleRow ? ((int) $sampleRow->rx_bytes + (int) $sampleRow->tx_bytes) : (int) ($domainByDevice[$did]['domain_total'] ?? 0);
            $routerTotal = max(1, (int) ($routerTrafficTotals[$device->router_id] ?? $totalBytes));
            $routerShare = round(($totalBytes / $routerTotal) * 100, 1);

            $entBytes = (int) ($domainByDevice[$did]['entertainment_bytes'] ?? 0);
            $nwBytes = (int) ($domainByDevice[$did]['non_work_bytes'] ?? 0);
            $domDenom = max($totalBytes, (int) ($domainByDevice[$did]['domain_total'] ?? 0), 1);
            $entPercent = min(100.0, round(($entBytes / $domDenom) * 100, 1));
            $nwPercent = min(100.0, round(($nwBytes / $domDenom) * 100, 1));
            $bypassHits = (int) ($bypassByDevice[$did] ?? 0);
            $topEntDomains = $domainByDevice[$did]['top_domains'] ?? [];

            $reasons = [];
            $code = null;
            $recLabel = null;
            $severity = 'low';
            $score = 0;

            $highEntertainment = $entBytes >= 100_000_000 || ($entPercent >= 35.0 && $entBytes >= 20_000_000);
            $heavyConsumer = $routerShare >= 20.0 && $totalBytes >= 150_000_000 && ! $device->bandwidth_limit_down;
            $hasBypass = $bypassHits >= 1;

            if ($highEntertainment && $device->access_profile === Device::PROFILE_NORMAL) {
                $strict = $entPercent >= 60.0 && $entBytes >= 200_000_000;
                $code = $strict ? Device::PROFILE_ONLY_CHAT_GOOGLE : Device::PROFILE_BLOCK_GAME_SOSMED;
                $recLabel = $strict ? 'Terapkan Pola B (Hanya WA/TG/Google)' : 'Terapkan Pola A (Blokir Game & Sosmed)';
                $severity = $strict ? 'high' : 'medium';
                $score += $strict ? 90 : 70;
                $domList = $topEntDomains !== [] ? ' ('.implode(', ', $topEntDomains).')' : '';
                $reasons[] = "Akses hiburan/sosmed/game {$this->calculator->formatBytes($entBytes)} ({$entPercent}%){$domList}";
            }

            if ($heavyConsumer) {
                if ($code === null) {
                    $code = 'limit_bandwidth';
                    $recLabel = 'Atur Limit / Child Queue Khusus';
                    $severity = $routerShare >= 35.0 ? 'high' : 'medium';
                }
                $score += $routerShare >= 35.0 ? 80 : 55;
                $reasons[] = "Mendominasi {$routerShare}% total bandwidth router ({$this->calculator->formatBytes($totalBytes)}) tanpa limit khusus";
            }

            if ($hasBypass) {
                if ($code === null) {
                    $code = 'audit_dns';
                    $recLabel = 'Audit Bypass DNS & Perketat Profil';
                    $severity = $bypassHits >= 10 ? 'high' : 'medium';
                }
                $score += min(60, $bypassHits * 5);
                $reasons[] = "Terdeteksi {$bypassHits}x upaya bypass DNS (DoT/DoH/Public DNS)";
            }

            if ($code === null) {
                continue;
            }

            $baseName = $device->displayName();
            $candidates[] = [
                'device_id' => $device->id,
                'router_name' => $device->router?->name ?? '-',
                'name' => $isMulti && $device->router ? "[{$device->router->name}] {$baseName}" : $baseName,
                'ip_address' => $device->ip_address,
                'is_protected' => $device->is_protected,
                'is_blocked' => $device->is_blocked,
                'access_profile' => $device->access_profile ?: Device::PROFILE_NORMAL,
                'access_profile_label' => $device->accessProfileLabel(),
                'access_profile_reason' => $device->access_profile_reason,
                'access_profile_schedule' => $device->access_profile_schedule ?: Device::SCHEDULE_ALWAYS,
                'access_profile_enforced' => (bool) $device->access_profile_enforced,
                'bandwidth_limit_up' => $device->bandwidth_limit_up,
                'bandwidth_limit_down' => $device->bandwidth_limit_down,
                'simple_queue_group' => $device->simple_queue_group,
                'total_bytes' => $totalBytes,
                'total_formatted' => $this->calculator->formatBytes($totalBytes),
                'router_share_percent' => $routerShare,
                'non_work_bytes' => $nwBytes,
                'non_work_formatted' => $this->calculator->formatBytes($nwBytes),
                'non_work_percent' => $nwPercent,
                'dns_bypass_hits' => $bypassHits,
                'top_non_work_domains' => $topEntDomains,
                'recommendation_code' => $code,
                'recommendation_label' => $device->is_protected ? 'Perangkat Terproteksi (Evaluasi Manual)' : $recLabel,
                'reason' => implode('; ', $reasons).'.',
                'severity' => $severity,
                'priority_score' => $score,
            ];
        }

        usort($candidates, fn (array $a, array $b) => $b['priority_score'] <=> $a['priority_score']);

        return [
            'top_users' => $topUsers,
            'policy_candidates' => array_slice($candidates, 0, 15),
            'active_devices_count' => $allDeviceTotals->count(),
            'active_by_router' => $activeByRouter,
            'restricted_devices_count' => $restrictedCount,
            'dns_bypass_count' => $totalDnsBypass,
        ];
    }

    /**
     * Build side-by-side SLA, utilization, and policy metrics per router.
     *
     * @param  Collection<int, Router>  $routers
     * @param  array<int, array{total_download_bytes: int, total_upload_bytes: int, peak_rx_bps: int}>  $trafficByRouter
     * @param  array<int, array{total: int, non_work: int}>  $catByRouter
     * @param  array<int, int>  $activeDevByRouter
     * @return array<int, array<string, mixed>>
     */
    private function buildRouterComparison(
        Collection $routers,
        array $trafficByRouter,
        array $catByRouter,
        array $activeDevByRouter,
        Carbon $start,
        Carbon $end,
    ): array {
        $routerIds = $routers->pluck('id')->all();

        // ISP SLA per router
        $ispRows = IspLinkCheck::query()
            ->selectRaw("router_id, COUNT(*) as total_checks, SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) as up_checks, SUM(CASE WHEN status = 'down' THEN 1 ELSE 0 END) as down_checks, AVG(CASE WHEN latency_ms IS NOT NULL THEN latency_ms END) as avg_latency")
            ->whereIn('router_id', $routerIds)
            ->whereBetween('checked_at', [$start, $end])
            ->groupBy('router_id')
            ->get()
            ->keyBy('router_id');

        // Restricted devices per router
        $restrictedByRouter = Device::query()
            ->selectRaw('router_id, COUNT(*) as cnt')
            ->whereIn('router_id', $routerIds)
            ->where(function ($q) {
                $q->where('access_profile', '!=', Device::PROFILE_NORMAL)
                    ->orWhere('is_blocked', true);
            })
            ->groupBy('router_id')
            ->pluck('cnt', 'router_id');

        // DNS bypass per router
        $bypassByRouter = DnsBypassEvent::query()
            ->selectRaw('router_id, SUM(hit_count) as hits')
            ->whereIn('router_id', $routerIds)
            ->whereBetween('last_detected_at', [$start, $end])
            ->groupBy('router_id')
            ->pluck('hits', 'router_id');

        // Alerts per router
        $alertsByRouter = AlertEvent::query()
            ->selectRaw('router_id, COUNT(*) as cnt')
            ->whereIn('router_id', $routerIds)
            ->where('event_type', 'triggered')
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('router_id')
            ->pluck('cnt', 'router_id');

        $result = [];
        foreach ($routers as $router) {
            $rTraffic = $trafficByRouter[$router->id] ?? [
                'total_download_bytes' => 0,
                'total_upload_bytes' => 0,
                'peak_rx_bps' => 0,
            ];
            $rTotalBytes = $rTraffic['total_download_bytes'] + $rTraffic['total_upload_bytes'];
            $capBps = max(1, (int) $router->wan_capacity_mbps) * 1_000_000;
            $peakUtil = round(($rTraffic['peak_rx_bps'] / $capBps) * 100, 1);

            $isp = $ispRows->get($router->id);
            $totalChecks = (int) ($isp?->total_checks ?? 0);
            $upChecks = (int) ($isp?->up_checks ?? 0);
            $downChecks = (int) ($isp?->down_checks ?? 0);
            $uptimePct = $totalChecks > 0 ? round(($upChecks / $totalChecks) * 100, 2) : 100.0;
            $avgLat = $isp && $isp->avg_latency !== null ? round((float) $isp->avg_latency, 1) : null;

            $catTotal = (int) ($catByRouter[$router->id]['total'] ?? 0);
            $catNonWork = (int) ($catByRouter[$router->id]['non_work'] ?? 0);
            $nonWorkPct = $catTotal > 0 ? round(($catNonWork / $catTotal) * 100, 1) : 0.0;

            $incidents = (int) ($alertsByRouter[$router->id] ?? 0);
            $health = ($uptimePct < 98.0 || $peakUtil >= 80.0 || $router->status === 'offline')
                ? 'critical'
                : (($peakUtil >= 50.0 || $nonWorkPct >= 40.0 || $incidents >= 5) ? 'attention' : 'good');

            $result[] = [
                'id' => $router->id,
                'name' => $router->name,
                'status' => $router->status,
                'wan_capacity_mbps' => (int) $router->wan_capacity_mbps,
                'total_bytes' => $rTotalBytes,
                'total_formatted' => $this->calculator->formatBytes($rTotalBytes),
                'peak_rx_bps' => $rTraffic['peak_rx_bps'],
                'peak_rx_formatted' => $this->calculator->formatRate($rTraffic['peak_rx_bps']),
                'peak_utilization_percent' => $peakUtil,
                'isp_uptime_percent' => $uptimePct,
                'isp_avg_latency_ms' => $avgLat,
                'isp_down_checks' => $downChecks,
                'non_work_bytes' => $catNonWork,
                'non_work_formatted' => $this->calculator->formatBytes($catNonWork),
                'non_work_percent' => $nonWorkPct,
                'active_devices' => (int) ($activeDevByRouter[$router->id] ?? 0),
                'restricted_devices' => (int) ($restrictedByRouter[$router->id] ?? 0),
                'dns_bypass_count' => (int) ($bypassByRouter[$router->id] ?? 0),
                'incident_count' => $incidents,
                'health_status' => $health,
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $routerIds
     * @return array{uptime_percent: float, avg_latency_ms: ?float, total_checks: int, down_checks: int}
     */
    private function buildIspStats(array $routerIds, Carbon $start, Carbon $end): array
    {
        $row = IspLinkCheck::query()
            ->selectRaw("COUNT(*) as total_checks, SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) as up_checks, SUM(CASE WHEN status = 'down' THEN 1 ELSE 0 END) as down_checks, AVG(CASE WHEN latency_ms IS NOT NULL THEN latency_ms END) as avg_latency")
            ->whereIn('router_id', $routerIds)
            ->whereBetween('checked_at', [$start, $end])
            ->first();

        $total = (int) ($row?->total_checks ?? 0);
        $up = (int) ($row?->up_checks ?? 0);
        $down = (int) ($row?->down_checks ?? 0);

        return [
            'uptime_percent' => $total > 0 ? round(($up / $total) * 100, 2) : 100.0,
            'avg_latency_ms' => $row && $row->avg_latency !== null ? round((float) $row->avg_latency, 1) : null,
            'total_checks' => $total,
            'down_checks' => $down,
        ];
    }

    /**
     * @param  array<int, int>  $routerIds
     * @return array{incidents: array<int, array<string, mixed>>, total_incident_count: int, isp_down_checks: int}
     */
    private function buildIncidents(array $routerIds, Carbon $start, Carbon $end): array
    {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        /** @var Collection<int, AlertEvent> $alerts */
        $alertsBase = AlertEvent::query()
            ->whereIn('router_id', $routerIds)
            ->where('event_type', 'triggered')
            ->whereBetween('created_at', [$start, $end]);

        $totalIncidentCount = (clone $alertsBase)->count();
        $alerts = $alertsBase
            ->with('router:id,name')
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
                'router_name' => $event->router?->name ?? '-',
                'severity' => $event->severity,
                'title' => $event->title,
                'value' => $event->current_value ?? '-',
                'message' => $event->message,
            ];
        }

        return [
            'incidents' => $incidents,
            'total_incident_count' => $totalIncidentCount,
            'isp_down_checks' => $ispDownCount,
        ];
    }

    /**
     * @return array{peak_utilization_percent: float, p95_utilization_percent: float, status: string, label: string}
     */
    private function evaluateCapacity(int $peakRxBps, int $p95RxBps, int $capacityMbps): array
    {
        $capBps = max(1, $capacityMbps) * 1_000_000;
        $peakPct = round(($peakRxBps / $capBps) * 100, 1);
        $p95Pct = round(($p95RxBps / $capBps) * 100, 1);

        if ($peakPct >= 80.0 || $p95Pct >= 75.0) {
            return [
                'peak_utilization_percent' => $peakPct,
                'p95_utilization_percent' => $p95Pct,
                'status' => 'critical',
                'label' => 'Kritis — Pertimbangkan Upgrade / LB',
            ];
        }

        if ($peakPct >= 50.0 || $p95Pct >= 45.0) {
            return [
                'peak_utilization_percent' => $peakPct,
                'p95_utilization_percent' => $p95Pct,
                'status' => 'warning',
                'label' => 'Padat — Optimalkan QoS / PCQ',
            ];
        }

        return [
            'peak_utilization_percent' => $peakPct,
            'p95_utilization_percent' => $p95Pct,
            'status' => 'healthy',
            'label' => 'Kapasitas Masih Lega',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $categories
     * @return array{non_work_bytes: int, work_bytes: int, non_work_percent: float, work_percent: float}
     */
    private function evaluateProductivity(array $categories): array
    {
        $nonWork = 0;
        $work = 0;

        foreach ($categories as $cat) {
            $bytes = (int) ($cat['total_bytes'] ?? 0);
            if (! empty($cat['is_non_work'])) {
                $nonWork += $bytes;
            } else {
                $work += $bytes;
            }
        }

        $total = $nonWork + $work;

        return [
            'non_work_bytes' => $nonWork,
            'work_bytes' => $work,
            'non_work_percent' => $total > 0 ? round(($nonWork / $total) * 100, 1) : 0.0,
            'work_percent' => $total > 0 ? round(($work / $total) * 100, 1) : 0.0,
        ];
    }

    /**
     * @param  array<string, mixed>  $traffic
     * @param  array<int, array<string, mixed>>  $categories
     * @param  array{uptime_percent: float, avg_latency_ms: ?float, total_checks: int, down_checks: int}  $ispStats
     * @param  array{incidents: array<int, array<string, mixed>>, total_incident_count: int, isp_down_checks: int}  $incidentSummary
     * @param  array{peak_utilization_percent: float, p95_utilization_percent: float, status: string, label: string}  $capacity
     * @param  array{non_work_bytes: int, work_bytes: int, non_work_percent: float, work_percent: float}  $productivity
     * @param  array<string, mixed>  $deviceAnalytics
     * @return array<string, mixed>
     */
    private function assembleSummary(
        array $traffic,
        array $categories,
        array $ispStats,
        array $incidentSummary,
        array $capacity,
        array $productivity,
        array $deviceAnalytics,
        int $duplicateIpCount = 0,
    ): array {
        $totalBytes = $traffic['total_download_bytes'] + $traffic['total_upload_bytes'];

        return [
            'total_download_bytes' => $traffic['total_download_bytes'],
            'total_upload_bytes' => $traffic['total_upload_bytes'],
            'total_bytes' => $totalBytes,
            'total_download_formatted' => $this->calculator->formatBytes($traffic['total_download_bytes']),
            'total_upload_formatted' => $this->calculator->formatBytes($traffic['total_upload_bytes']),
            'total_formatted' => $this->calculator->formatBytes($totalBytes),
            'peak_download_bps' => $traffic['peak_rx_bps'],
            'peak_download_formatted' => $this->calculator->formatRate($traffic['peak_rx_bps']),
            'avg_download_formatted' => $this->calculator->formatRate($traffic['avg_rx_bps']),
            'p95_download_formatted' => $this->calculator->formatRate($traffic['p95_rx_bps']),
            'peak_utilization_percent' => $capacity['peak_utilization_percent'],
            'p95_utilization_percent' => $capacity['p95_utilization_percent'],
            'capacity_status' => $capacity['status'],
            'capacity_label' => $capacity['label'],
            'busiest_hour' => $traffic['busiest_hour'] ?? '-',
            'top_category' => $categories[0]['name'] ?? '-',
            'non_work_bytes' => $productivity['non_work_bytes'],
            'non_work_formatted' => $this->calculator->formatBytes($productivity['non_work_bytes']),
            'non_work_percent' => $productivity['non_work_percent'],
            'work_bytes' => $productivity['work_bytes'],
            'work_formatted' => $this->calculator->formatBytes($productivity['work_bytes']),
            'work_percent' => $productivity['work_percent'],
            'isp_uptime_percent' => $ispStats['uptime_percent'],
            'isp_avg_latency_ms' => $ispStats['avg_latency_ms'],
            'incident_count' => $incidentSummary['total_incident_count'],
            'isp_down_checks' => $incidentSummary['isp_down_checks'],
            'active_devices_count' => $deviceAnalytics['active_devices_count'],
            'restricted_devices_count' => $deviceAnalytics['restricted_devices_count'],
            'dns_bypass_count' => $deviceAnalytics['dns_bypass_count'],
            'duplicate_ip_count' => $duplicateIpCount,
        ];
    }

    /**
     * Generate management-ready executive policy recommendations based on observed telemetry.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $workHours
     * @param  array<int, array<string, mixed>>  $topUsers
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array{level: string, category: string, title: string, detail: string, action: string}>
     */
    private function buildPolicyRecommendations(
        array $summary,
        array $workHours,
        array $topUsers,
        array $candidates,
        int $capacityMbps,
    ): array {
        $recs = [];

        // 1. Capacity planning
        $peakPct = (float) $summary['peak_utilization_percent'];
        $p95Pct = (float) $summary['p95_utilization_percent'];
        if ($summary['capacity_status'] === 'critical') {
            $recs[] = [
                'level' => 'critical',
                'category' => 'Kapasitas WAN',
                'title' => "Utilisasi Puncak Mencapai {$peakPct}% dari {$capacityMbps} Mbps",
                'detail' => "Beban puncak ({$summary['peak_download_formatted']}) dan persentil P95 ({$summary['p95_download_formatted']} / {$p95Pct}%) mendekati batas kapasitas, terutama sekitar pukul {$summary['busiest_hour']}.",
                'action' => 'Pertimbangkan upgrade paket ISP, aktifkan Load Balance multi-ISP, atau batasi trafik non-kerja pada jam sibuk.',
            ];
        } elseif ($summary['capacity_status'] === 'warning') {
            $recs[] = [
                'level' => 'warning',
                'category' => 'Kapasitas WAN',
                'title' => "Beban Puncak Menengah ({$peakPct}% dari {$capacityMbps} Mbps)",
                'detail' => "Puncak download mencapai {$summary['peak_download_formatted']} (P95 {$summary['p95_download_formatted']}) pada jam sibuk {$summary['busiest_hour']}.",
                'action' => 'Pastikan Queue Parent-Child + PCQ aktif agar perangkat prioritas & operasional tetap lancar di jam sibuk.',
            ];
        } else {
            $recs[] = [
                'level' => 'info',
                'category' => 'Kapasitas WAN',
                'title' => "Kapasitas Bandwidth Masih Lega (Puncak {$peakPct}%)",
                'detail' => "Puncak download {$summary['peak_download_formatted']} (P95 {$summary['p95_download_formatted']}) dari kapasitas {$capacityMbps} Mbps; belum diperlukan upgrade bandwidth.",
                'action' => 'Pertahankan konfigurasi Load Balance & QoS saat ini dan pantau tren mingguan.',
            ];
        }

        // 2. Productivity / Non-work traffic
        $nwPct = (float) $summary['non_work_percent'];
        $workHourNwPct = (float) $workHours['work_hours_non_work_percent'];
        if ($nwPct >= 35.0 || $workHourNwPct >= 30.0) {
            $recs[] = [
                'level' => $nwPct >= 55.0 ? 'critical' : 'warning',
                'category' => 'Produktivitas & Aplikasi',
                'title' => "Trafik Non-Kerja Cukup Tinggi ({$nwPct}% Total, {$workHourNwPct}% Jam Kerja)",
                'detail' => "Sebesar {$summary['non_work_formatted']} terpakai untuk Game Online, Media Sosial, Streaming, atau Download Besar ({$workHours['work_hours_non_work_formatted']} terjadi pada {$workHours['work_hours_label']}).",
                'action' => 'Terapkan Profil Akses Pola A (Blokir Game & Sosmed) atau Pola B (Hanya WA/TG/Google) pada perangkat kandidat di bawah.',
            ];
        } elseif (($summary['non_work_bytes'] + $summary['work_bytes']) > 0) {
            $recs[] = [
                'level' => 'info',
                'category' => 'Produktivitas & Aplikasi',
                'title' => "Proporsi Trafik Kerja Sehat ({$summary['work_percent']}% Kerja vs {$nwPct}% Non-Kerja)",
                'detail' => "Porsi trafik hiburan/non-kerja pada jam kerja ({$workHours['work_hours_label']}) terkendali di {$workHourNwPct}%.",
                'action' => 'Lanjutkan pemantauan berkala dan evaluasi Top Domain setiap pekan.',
            ];
        }

        // 3. Bandwidth concentration / fairness
        $top3 = array_slice($topUsers, 0, 3);
        $top3Percent = round(array_sum(array_column($top3, 'percent')), 1);
        if (count($top3) > 0 && $top3Percent >= 45.0) {
            $leader = $top3[0];
            $recs[] = [
                'level' => $top3Percent >= 65.0 ? 'warning' : 'info',
                'category' => 'Keadilan Bandwidth',
                'title' => count($top3)." Perangkat Teratas Mendominasi {$top3Percent}% Total Bandwidth",
                'detail' => "Pengguna terbesar adalah {$leader['name']} ({$leader['ip_address']}) sebesar {$leader['total_formatted']} ({$leader['percent']}%).",
                'action' => 'Pisahkan perangkat pemakai berat / Access Point WiFi ke Child Queue tersendiri agar PC staf lain tidak terdampak.',
            ];
        }

        // 4. ISP SLA stability
        $uptime = (float) $summary['isp_uptime_percent'];
        if ($summary['isp_down_checks'] > 0 || $uptime < 99.0) {
            $recs[] = [
                'level' => $uptime < 97.0 ? 'critical' : 'warning',
                'category' => 'SLA & Kestabilan ISP',
                'title' => "Terdeteksi Gangguan Link ISP (Uptime {$uptime}%)",
                'detail' => "Tercatat {$summary['isp_down_checks']}x pengecekan ISP berstatus DOWN selama periode laporan.",
                'action' => 'Evaluasi kualitas link per router pada tabel Komparasi Router dan pastikan failover multi-ISP berjalan otomatis.',
            ];
        }

        // 5. DNS security & compliance
        if ($summary['dns_bypass_count'] > 0) {
            $recs[] = [
                'level' => 'warning',
                'category' => 'Keamanan & Kepatuhan DNS',
                'title' => "Terdeteksi {$summary['dns_bypass_count']}x Upaya Bypass DNS",
                'detail' => 'Sebagian perangkat mencoba melewati DNS router (Public DNS / DoT / DoH), yang dapat mengaburkan pencatatan domain.',
                'action' => 'Periksa perangkat yang ditandai pada Matriks Kandidat dan pastikan rule blokir DoT (:853) serta DoH aktif.',
            ];
        }

        // 6. Actionable candidates summary
        if (count($candidates) > 0) {
            $recs[] = [
                'level' => 'warning',
                'category' => 'Tindak Lanjut Kebijakan',
                'title' => count($candidates).' Perangkat Memenuhi Kriteria Penyesuaian Kebijakan',
                'detail' => 'Ditemukan perangkat dengan konsumsi hiburan tinggi, dominasi bandwidth, atau upaya bypass DNS tanpa pembatasan aktif.',
                'action' => 'Tinjau tabel Matriks Kandidat Kebijakan di bawah dan terapkan Pola A, Pola B, atau Limit Bandwidth dari menu Perangkat.',
            ];
        }

        // 7. Cross-router duplicate IP hygiene
        $dupCount = (int) ($summary['duplicate_ip_count'] ?? 0);
        if ($dupCount > 0) {
            $recs[] = [
                'level' => 'warning',
                'category' => 'Audit IP Lintas Router',
                'title' => "Ditemukan {$dupCount} IP Terdaftar di Lebih dari 1 Router",
                'detail' => 'Sebagian IP tercatat pada whitelist ALLOWED-INTERNET, profil akses Pola A/B, blokir, atau Simple Queue di beberapa MikroTik sekaligus.',
                'action' => 'Tinjau tabel Audit Duplikat IP Lintas Router di bawah dan bersihkan entri pada router yang bukan pemilik utamanya.',
            ];
        }

        return $recs;
    }

    /**
     * @param  array<int, int>  $values
     */
    private function calculatePercentile(array $values, int $percentile): int
    {
        $count = count($values);
        if ($count === 0) {
            return 0;
        }
        sort($values);
        $index = (int) ceil(($percentile / 100) * $count) - 1;
        $index = max(0, min($count - 1, $index));

        return (int) $values[$index];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function resolveRange(string $period, ?string $from, ?string $to): array
    {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        if ($period === 'weekly') {
            return [
                now()->timezone($tz)->subDays(6)->startOfDay()->utc(),
                now()->timezone($tz)->endOfDay()->utc(),
                'Mingguan (7 Hari Terakhir)',
            ];
        }

        if ($period === 'custom') {
            $start = $this->parseSafeDate($from, $tz, false) ?? now()->subHours(24)->utc();
            $end = $this->parseSafeDate($to, $tz, true) ?? now()->timezone($tz)->endOfDay()->utc();
            if ($end->lt($start)) {
                $end = $start->copy()->timezone($tz)->endOfDay()->utc();
            }

            return [$start, $end, 'Rentang Kustom'];
        }

        return [
            now()->subHours(24)->utc(),
            now()->timezone($tz)->endOfDay()->utc(),
            'Harian (24 Jam Terakhir)',
        ];
    }

    private function parseSafeDate(?string $raw, string $tz, bool $endOfDay): ?Carbon
    {
        $clean = trim((string) $raw);
        if ($clean === '') {
            return null;
        }

        try {
            $parsed = Carbon::parse($clean, $tz);

            return ($endOfDay ? $parsed->endOfDay() : $parsed->startOfDay())->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
