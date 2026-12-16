<?php

namespace App\Http\Controllers;

use App\Models\AlertEvent;
use App\Models\Device;
use App\Models\DnsBypassEvent;
use App\Models\IspLinkCheck;
use App\Models\Router;
use App\Models\TrafficAggregate;
use App\Models\TrafficMetric;
use App\Services\ActiveRouterResolver;
use App\Services\BandwidthCalculator;
use App\Services\TrafficWindowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public const ALL_WAN_INTERFACE = '__all_wan__';

    public function __construct(
        private readonly BandwidthCalculator $calculator,
        private readonly ActiveRouterResolver $routerResolver,
        private readonly TrafficWindowService $windowService,
    ) {}

    public function index(Request $request): Response
    {
        $routers = $this->routerResolver->resolveRouters($request);
        $range = $this->sanitizeRange((string) $request->query('range', 'live'));
        $interface = $request->query('interface') ? (string) $request->query('interface') : null;
        $routerInterfaces = $this->extractRouterInterfaces($request);

        return Inertia::render('Dashboard/Index', [
            'initialData' => $routers->isNotEmpty() ? $this->buildPayload($routers, $interface, $range, $routerInterfaces) : null,
            'selectedRange' => $range,
            'selectedInterface' => $interface,
        ]);
    }

    public function metrics(Request $request): JsonResponse
    {
        $routers = $this->routerResolver->resolveRouters($request);
        if ($routers->isEmpty()) {
            return response()->json(['data' => null]);
        }

        $range = $this->sanitizeRange((string) $request->query('range', 'live'));
        $interface = $request->query('interface') ? (string) $request->query('interface') : null;
        $routerInterfaces = $this->extractRouterInterfaces($request);

        return response()->json([
            'data' => $this->buildPayload($routers, $interface, $range, $routerInterfaces),
        ]);
    }

    /**
     * Return per-device, domain, and category breakdown for a clicked chart bucket window.
     */
    public function trafficWindow(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start' => ['required', 'date'],
            'end' => ['required', 'date'],
            'router_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $start = $this->windowService->parseDateTime((string) $validated['start']);
        $end = $this->windowService->parseDateTime((string) $validated['end']);
        if ($end->lt($start)) {
            $end = $start->copy()->endOfMinute();
        }

        $routers = $this->routerResolver->resolveRouters($request);
        if ($routers->isEmpty()) {
            return response()->json(['data' => null], 404);
        }

        $limit = (int) ($validated['limit'] ?? 8);
        $tz = config('netwatch.timezone', 'Asia/Jakarta');
        $singleRouter = $routers->count() === 1 ? $routers->first() : null;

        return response()->json([
            'data' => [
                'router' => [
                    'id' => $singleRouter?->id,
                    'name' => $singleRouter ? $singleRouter->name : "Semua MikroTik ({$routers->count()} Router)",
                ],
                'window' => [
                    'start' => $start->copy()->timezone($tz)->toIso8601String(),
                    'end' => $end->copy()->timezone($tz)->toIso8601String(),
                    'label' => $this->windowService->formatWindowLabel($start, $end),
                ],
                'top_users' => $this->windowService->topUsers($routers, $start, $end, $limit),
                'top_domains' => $this->windowService->topDomains($routers, $start, $end, $limit),
                'categories' => $this->windowService->categories($routers, $start, $end),
            ],
        ]);
    }

    /**
     * Build dashboard payload for either 1 selected router or all active routers simultaneously.
     *
     * @param  Collection<int, Router>  $routers
     * @param  array<int, string>  $routerInterfaces
     * @return array<string, mixed>
     */
    private function buildPayload(Collection $routers, ?string $requestedInterface, string $range, array $routerInterfaces = []): array
    {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');
        $isMulti = $routers->count() > 1;
        $routerIds = $routers->pluck('id')->all();
        $routersById = $routers->keyBy('id');

        // Build simultaneous overview card for each router.
        $routersOverview = [];
        $totalWanRxBps = 0;
        $totalWanTxBps = 0;
        $totalWanCapacityMbps = 0;
        $allIspTargets = [];
        $anyRouterOffline = false;
        $anyIspDown = false;
        $interfaceOptions = [];

        $deviceCounts = Device::query()
            ->selectRaw('router_id, COUNT(*) as total, SUM(CASE WHEN is_online = 1 THEN 1 ELSE 0 END) as online, SUM(CASE WHEN is_blocked = 1 THEN 1 ELSE 0 END) as blocked')
            ->whereIn('router_id', $routerIds)
            ->groupBy('router_id')
            ->get()
            ->keyBy('router_id');

        $dnsBypassByRouter = DnsBypassEvent::query()
            ->selectRaw('router_id, COUNT(*) as cnt')
            ->whereIn('router_id', $routerIds)
            ->where('last_detected_at', '>=', now()->subDay())
            ->groupBy('router_id')
            ->pluck('cnt', 'router_id');

        // Batch-load latest WAN traffic & ISP ping rows across all routers to eliminate per-interface/target N+1 queries.
        $allWanIfaces = $routers->flatMap(fn (Router $r) => $r->wanInterfaces())->unique()->values()->all();
        $latestMetricIds = $allWanIfaces !== []
            ? TrafficMetric::query()
                ->selectRaw('MAX(id) as max_id')
                ->whereIn('router_id', $routerIds)
                ->whereIn('interface_name', $allWanIfaces)
                ->groupBy('router_id', 'interface_name')
                ->pluck('max_id')
            : collect();
        $latestMetricsByKey = $latestMetricIds->isNotEmpty()
            ? TrafficMetric::query()
                ->select(['router_id', 'interface_name', 'rx_bps', 'tx_bps'])
                ->whereIn('id', $latestMetricIds)
                ->get()
                ->keyBy(fn (TrafficMetric $m) => "{$m->router_id}|{$m->interface_name}")
            : collect();

        $allTargetsList = $routers->flatMap(fn (Router $r) => $r->isp_ping_targets ?: ['8.8.8.8'])->unique()->values()->all();
        $latestIspIds = IspLinkCheck::query()
            ->selectRaw('MAX(id) as max_id')
            ->whereIn('router_id', $routerIds)
            ->whereIn('target', $allTargetsList)
            ->groupBy('router_id', 'target')
            ->pluck('max_id');
        $latestIspByKey = $latestIspIds->isNotEmpty()
            ? IspLinkCheck::query()
                ->whereIn('id', $latestIspIds)
                ->get()
                ->keyBy(fn (IspLinkCheck $c) => "{$c->router_id}|{$c->target}")
            : collect();

        foreach ($routers as $router) {
            $wanInterfaces = $router->wanInterfaces();
            $monitored = array_values(array_unique(array_merge(
                $wanInterfaces,
                array_filter($router->monitored_interfaces ?: [], fn (string $i) => ! str_contains($i, ','))
            )));

            $routerIfaceOptions = [];
            if (count($wanInterfaces) > 1) {
                $routerIfaceOptions[] = [
                    'value' => self::ALL_WAN_INTERFACE,
                    'label' => 'Total Semua WAN ('.count($wanInterfaces).' Port)',
                ];

                if (! $isMulti) {
                    $interfaceOptions[self::ALL_WAN_INTERFACE] = [
                        'value' => self::ALL_WAN_INTERFACE,
                        'label' => 'Total Semua WAN ('.count($wanInterfaces).' Port)',
                        'router_id' => $router->id,
                        'interface' => self::ALL_WAN_INTERFACE,
                    ];
                }
            }

            foreach ($monitored as $iface) {
                $routerIfaceOptions[] = [
                    'value' => $iface,
                    'label' => $iface,
                ];

                $key = $isMulti ? "{$router->id}::{$iface}" : $iface;
                $interfaceOptions[$key] = [
                    'value' => $key,
                    'label' => $isMulti ? "{$router->name} — {$iface}" : $iface,
                    'router_id' => $router->id,
                    'interface' => $iface,
                ];
            }

            $validRouterIfaceValues = array_column($routerIfaceOptions, 'value');
            $defaultRouterIface = count($wanInterfaces) > 1
                ? self::ALL_WAN_INTERFACE
                : $router->primaryWanInterface();
            $requestedForRouter = $routerInterfaces[$router->id] ?? null;
            $activeRouterIface = ($requestedForRouter && in_array($requestedForRouter, $validRouterIfaceValues, true))
                ? $requestedForRouter
                : $defaultRouterIface;

            $rWanRx = 0;
            $rWanTx = 0;
            foreach ($wanInterfaces as $wanIface) {
                $latest = $latestMetricsByKey->get("{$router->id}|{$wanIface}");

                if ($latest) {
                    $rWanRx += $latest->rx_bps;
                    $rWanTx += $latest->tx_bps;
                }
            }

            $totalWanRxBps += $rWanRx;
            $totalWanTxBps += $rWanTx;
            $totalWanCapacityMbps += max(1, $router->wan_capacity_mbps);

            $rCapBps = max(1, $router->wan_capacity_mbps) * 1_000_000;
            $rUtil = round((max($rWanRx, $rWanTx) / $rCapBps) * 100, 1);

            $ispTargets = $router->isp_ping_targets ?: ['8.8.8.8'];
            $ispChecks = collect($ispTargets)
                ->map(fn (string $t) => $latestIspByKey->get("{$router->id}|{$t}"))
                ->filter()
                ->values();

            $rIspUp = $ispChecks->isEmpty() || $ispChecks->contains(fn (IspLinkCheck $c) => $c->status === 'up');
            $rLatency = $ispChecks->whereNotNull('latency_ms')->avg('latency_ms');

            if ($router->status === 'offline') {
                $anyRouterOffline = true;
            }
            if (! $rIspUp) {
                $anyIspDown = true;
            }

            foreach ($ispChecks as $check) {
                $allIspTargets[] = [
                    'router_name' => $router->name,
                    'target' => $check->target,
                    'status' => $check->status,
                    'latency_ms' => $check->latency_ms,
                    'packet_loss_percent' => $check->packet_loss_percent,
                ];
            }

            $rHealth = 'normal';
            if ($router->status === 'offline' || ! $rIspUp || $rUtil >= 85 || $router->cpu_load >= 85) {
                $rHealth = 'kritis';
            } elseif ($rUtil >= 65 || $router->cpu_load >= 65) {
                $rHealth = 'waspada';
            }

            $counts = $deviceCounts->get($router->id);
            $memPercent = $router->memory_total_mb > 0
                ? round(($router->memory_used_mb / $router->memory_total_mb) * 100, 1)
                : 0;

            $routersOverview[] = [
                'id' => $router->id,
                'name' => $router->name,
                'host' => $router->host,
                'status' => $router->status,
                'health_status' => $rHealth,
                'cpu_load' => $router->cpu_load,
                'memory_used_mb' => $router->memory_used_mb,
                'memory_total_mb' => $router->memory_total_mb,
                'memory_percent' => $memPercent,
                'uptime' => $router->uptime ?? '-',
                'routeros_version' => $router->routeros_version ?? '-',
                'wan_interface' => $router->wan_interface,
                'wan_capacity_mbps' => $router->wan_capacity_mbps,
                'wan_rx_formatted' => $this->calculator->formatRate($rWanRx),
                'wan_tx_formatted' => $this->calculator->formatRate($rWanTx),
                'wan_utilization_percent' => $rUtil,
                'isp_status' => $rIspUp ? 'up' : 'down',
                'isp_latency_ms' => $rLatency !== null ? round((float) $rLatency, 1) : null,
                'isp_targets_count' => count($ispTargets),
                'devices_online' => (int) ($counts->online ?? 0),
                'devices_total' => (int) ($counts->total ?? 0),
                'devices_blocked' => (int) ($counts->blocked ?? 0),
                'dns_bypass_24h' => (int) ($dnsBypassByRouter[$router->id] ?? 0),
                'last_polled_at' => $router->last_polled_at?->timezone($tz)->format('H:i:s, d M Y'),
                'last_error' => $router->last_error,
                'interfaces' => $routerIfaceOptions,
                'active_interface' => $activeRouterIface,
                'chart' => $this->buildTrafficSeries($router, $activeRouterIface, $range),
            ];
        }

        $primaryRouter = $routers->first();
        $totalCapacityBps = max(1, $totalWanCapacityMbps) * 1_000_000;
        $wanUtilPercent = round((max($totalWanRxBps, $totalWanTxBps) / $totalCapacityBps) * 100, 1);
        $maxCpu = (int) $routers->max('cpu_load');
        $avgLatency = collect($allIspTargets)->whereNotNull('latency_ms')->avg('latency_ms');

        // Overall health indicator (normal / waspada / kritis) per FR-04
        $healthStatus = 'normal';
        $healthHeadline = $isMulti
            ? "Seluruh {$routers->count()} MikroTik berjalan normal dan stabil."
            : 'Jaringan berjalan normal dan stabil.';

        if ($anyRouterOffline) {
            $offlineNames = $routers->where('status', 'offline')->pluck('name')->implode(', ');
            $healthStatus = 'kritis';
            $healthHeadline = "Router tidak terjangkau (Offline): {$offlineNames}. Menampilkan data terakhir.";
        } elseif ($anyIspDown) {
            $healthStatus = 'kritis';
            $healthHeadline = 'Salah satu atau lebih link ISP terdeteksi putus (Down). Cek halaman Pemantauan ISP.';
        } elseif ($wanUtilPercent >= 85 || $maxCpu >= 85) {
            $healthStatus = 'kritis';
            $healthHeadline = "Bandwidth WAN jenuh ({$wanUtilPercent}%) atau CPU router tinggi ({$maxCpu}%). Periksa Top User di bawah.";
        } elseif ($wanUtilPercent >= 65 || $maxCpu >= 65) {
            $healthStatus = 'waspada';
            $healthHeadline = "Pemakaian WAN meningkat ({$wanUtilPercent}% kapasitas). Pantau pengguna teratas.";
        }

        // Resolve active interface for traffic chart.
        $defaultOption = reset($interfaceOptions) ?: [
            'value' => $primaryRouter->primaryWanInterface(),
            'label' => $primaryRouter->primaryWanInterface(),
            'router_id' => $primaryRouter->id,
            'interface' => $primaryRouter->primaryWanInterface(),
        ];
        $selectedOption = ($requestedInterface && isset($interfaceOptions[$requestedInterface]))
            ? $interfaceOptions[$requestedInterface]
            : $defaultOption;
        /** @var Router $chartRouter */
        $chartRouter = $routersById->get($selectedOption['router_id']) ?? $primaryRouter;

        $onlineDevicesCount = (int) $deviceCounts->sum('online');
        $blockedDevicesCount = (int) $deviceCounts->sum('blocked');
        $totalDevicesCount = (int) $deviceCounts->sum('total');

        $topUsers = Device::query()
            ->with('router:id,name')
            ->whereIn('router_id', $routerIds)
            ->where('is_online', true)
            ->orderByRaw('(current_rx_bps + current_tx_bps) DESC')
            ->limit(5)
            ->get();

        $totalUserBps = max(1, (int) Device::whereIn('router_id', $routerIds)
            ->where('is_online', true)
            ->selectRaw('COALESCE(SUM(current_rx_bps + current_tx_bps), 0) as total')
            ->value('total'));

        $topUsersPayload = $topUsers->map(function (Device $d) use ($totalUserBps): array {
            $total = $d->current_rx_bps + $d->current_tx_bps;

            return [
                'id' => $d->id,
                'router_id' => $d->router_id,
                'router_name' => $d->router?->name ?? '-',
                'name' => $d->displayName(),
                'ip_address' => $d->ip_address,
                'mac_address' => $d->mac_address,
                'download_bps' => $d->current_rx_bps,
                'upload_bps' => $d->current_tx_bps,
                'total_bps' => $total,
                'download_formatted' => $this->calculator->formatRate($d->current_rx_bps),
                'upload_formatted' => $this->calculator->formatRate($d->current_tx_bps),
                'total_formatted' => $this->calculator->formatRate($total),
                'percent' => round(($total / $totalUserBps) * 100, 1),
                'is_protected' => $d->is_protected,
                'is_blocked' => $d->is_blocked,
                'access_profile' => $d->access_profile ?: Device::PROFILE_NORMAL,
                'access_profile_label' => $d->accessProfileLabel(),
                'access_profile_reason' => $d->access_profile_reason,
                'access_profile_schedule' => $d->access_profile_schedule ?: Device::SCHEDULE_ALWAYS,
                'access_profile_enforced' => (bool) $d->access_profile_enforced,
                'bandwidth_limit_up' => $d->bandwidth_limit_up,
                'bandwidth_limit_down' => $d->bandwidth_limit_down,
                'dns_bypass_suspected' => $d->dns_bypass_suspected,
            ];
        })->all();

        $recentAlerts = AlertEvent::query()
            ->with('router:id,name')
            ->whereIn('router_id', $routerIds)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn (AlertEvent $e) => [
                'id' => $e->id,
                'router_name' => $e->router?->name ?? '-',
                'event_type' => $e->event_type,
                'severity' => $e->severity,
                'title' => $e->title,
                'message' => $e->message,
                'current_value' => $e->current_value,
                'time' => $e->created_at?->timezone($tz)->format('H:i, d M'),
            ])
            ->all();

        $dnsBypassCount = (int) $dnsBypassByRouter->sum();

        $totalMemUsed = (int) $routers->sum('memory_used_mb');
        $totalMemCap = (int) $routers->sum('memory_total_mb');

        return [
            'is_multi_mode' => $isMulti,
            'routers_overview' => $routersOverview,
            'router' => [
                'id' => $isMulti ? null : $primaryRouter->id,
                'name' => $isMulti ? "Semua MikroTik ({$routers->count()} Router)" : $primaryRouter->name,
                'host' => $isMulti ? "{$routers->where('status', 'online')->count()}/{$routers->count()} Online" : $primaryRouter->host,
                'status' => $anyRouterOffline ? 'offline' : $primaryRouter->status,
                'cpu_load' => $isMulti ? (int) round($routers->avg('cpu_load')) : $primaryRouter->cpu_load,
                'memory_used_mb' => $totalMemUsed,
                'memory_total_mb' => $totalMemCap,
                'memory_percent' => $totalMemCap > 0 ? round(($totalMemUsed / $totalMemCap) * 100, 1) : 0,
                'uptime' => $isMulti ? "{$routers->where('status', 'online')->count()} aktif" : ($primaryRouter->uptime ?? '-'),
                'routeros_version' => $isMulti ? 'Multi-Router' : ($primaryRouter->routeros_version ?? '-'),
                'wan_interface' => $isMulti ? 'Total Semua WAN' : $primaryRouter->wan_interface,
                'wan_capacity_mbps' => $totalWanCapacityMbps,
                'last_polled_at' => $routers->max('last_polled_at')?->timezone($tz)->format('H:i:s, d M Y'),
                'last_error' => $primaryRouter->last_error,
                'technician_max_block_minutes' => (int) ($routers->min('technician_max_block_minutes') ?? 60),
            ],
            'health' => [
                'status' => $healthStatus,
                'headline' => $healthHeadline,
            ],
            'wan' => [
                'rx_bps' => $totalWanRxBps,
                'tx_bps' => $totalWanTxBps,
                'rx_formatted' => $this->calculator->formatRate($totalWanRxBps),
                'tx_formatted' => $this->calculator->formatRate($totalWanTxBps),
                'utilization_percent' => $wanUtilPercent,
            ],
            'isp' => [
                'status' => $anyIspDown ? 'down' : 'up',
                'latency_ms' => $avgLatency !== null ? round((float) $avgLatency, 1) : null,
                'targets' => $allIspTargets,
            ],
            'devices' => [
                'online' => $onlineDevicesCount,
                'total' => $totalDevicesCount,
                'blocked' => $blockedDevicesCount,
                'dns_bypass_24h' => $dnsBypassCount,
            ],
            'interfaces' => array_values($interfaceOptions),
            'active_interface' => $selectedOption['value'],
            'range' => $range,
            'chart' => $this->buildTrafficSeries($chartRouter, $selectedOption['interface'], $range),
            'top_users' => $topUsersPayload,
            'recent_alerts' => $recentAlerts,
        ];
    }

    /**
     * @return array{labels: array<int, string>, rx_bps: array<int, int>, tx_bps: array<int, int>, buckets: array<int, array{start: string, end: string, label: string, range_label: string}>, unit: string, divisor: int}
     */
    private function buildTrafficSeries(Router $router, string $interface, string $range): array
    {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');
        $targetInterfaces = $interface === self::ALL_WAN_INTERFACE
            ? $router->wanInterfaces()
            : [$interface];

        $labels = [];
        $rx = [];
        $tx = [];
        $bucketsMeta = [];

        if (in_array($range, ['live', '1h'], true)) {
            $since = $range === 'live' ? now()->subMinutes(30) : now()->subHour();
            $rows = TrafficMetric::query()
                ->where('router_id', $router->id)
                ->whereIn('interface_name', $targetInterfaces)
                ->where('recorded_at', '>=', $since)
                ->orderBy('recorded_at')
                ->orderBy('id')
                ->get();

            if (count($targetInterfaces) === 1) {
                foreach ($rows as $row) {
                    $localTime = $row->recorded_at->timezone($tz);
                    $start = $localTime->copy()->startOfMinute();
                    $end = $localTime->copy()->endOfMinute();
                    $label = $localTime->format('H:i');

                    $labels[] = $label;
                    $rx[] = $row->rx_bps;
                    $tx[] = $row->tx_bps;
                    $bucketsMeta[] = [
                        'start' => $start->toIso8601String(),
                        'end' => $end->toIso8601String(),
                        'label' => $label,
                        'range_label' => $localTime->format('d M Y, H:i').' WIB',
                    ];
                }
            } else {
                // Aggregate multiple WAN ports per minute without double-counting duplicate samples in the same minute.
                $buckets = [];
                foreach ($rows as $row) {
                    $localTime = $row->recorded_at->timezone($tz);
                    $key = $localTime->format('Y-m-d H:i');
                    $buckets[$key]['label'] = $localTime->format('H:i');
                    $buckets[$key]['time'] = $localTime;
                    $buckets[$key]['ifaces'][$row->interface_name] = [
                        'rx' => $row->rx_bps,
                        'tx' => $row->tx_bps,
                    ];
                }

                foreach ($buckets as $bucket) {
                    $localTime = $bucket['time'];
                    $labels[] = $bucket['label'];
                    $rx[] = array_sum(array_column($bucket['ifaces'], 'rx'));
                    $tx[] = array_sum(array_column($bucket['ifaces'], 'tx'));
                    $bucketsMeta[] = [
                        'start' => $localTime->copy()->startOfMinute()->toIso8601String(),
                        'end' => $localTime->copy()->endOfMinute()->toIso8601String(),
                        'label' => $bucket['label'],
                        'range_label' => $localTime->format('d M Y, H:i').' WIB',
                    ];
                }
            }
        } else {
            $days = match ($range) {
                '7d' => 7,
                '30d' => 30,
                default => 1,
            };
            $granularity = $days > 7 ? 'daily' : 'hourly';
            $format = $days > 7 ? 'd M' : ($days > 1 ? 'd M H:i' : 'H:i');

            $rows = TrafficAggregate::query()
                ->where('router_id', $router->id)
                ->whereIn('interface_name', $targetInterfaces)
                ->where('granularity', $granularity)
                ->where('bucket_start', '>=', now()->subDays($days))
                ->orderBy('bucket_start')
                ->get();

            if ($rows->isEmpty() && $granularity === 'daily') {
                $rows = TrafficAggregate::query()
                    ->where('router_id', $router->id)
                    ->whereIn('interface_name', $targetInterfaces)
                    ->where('granularity', 'hourly')
                    ->where('bucket_start', '>=', now()->subDays($days))
                    ->orderBy('bucket_start')
                    ->get();
                $granularity = 'hourly';
                $format = 'd M H:i';
            }

            $makeBucketWindow = static function ($localTime) use ($granularity): array {
                if ($granularity === 'daily') {
                    return [
                        'start' => $localTime->copy()->startOfDay()->toIso8601String(),
                        'end' => $localTime->copy()->endOfDay()->toIso8601String(),
                        'range_label' => $localTime->format('d M Y').' (Seharian)',
                    ];
                }

                $start = $localTime->copy();
                $end = $localTime->copy()->addHour()->subSecond();

                return [
                    'start' => $start->toIso8601String(),
                    'end' => $end->toIso8601String(),
                    'range_label' => $start->format('d M Y, H:i').'–'.$end->format('H:i').' WIB',
                ];
            };

            if (count($targetInterfaces) === 1) {
                foreach ($rows as $row) {
                    $localTime = $row->bucket_start->timezone($tz);
                    $label = $localTime->format($format);
                    $win = $makeBucketWindow($localTime);

                    $labels[] = $label;
                    $rx[] = $row->avg_rx_bps;
                    $tx[] = $row->avg_tx_bps;
                    $bucketsMeta[] = [
                        'start' => $win['start'],
                        'end' => $win['end'],
                        'label' => $label,
                        'range_label' => $win['range_label'],
                    ];
                }
            } else {
                $buckets = [];
                foreach ($rows as $row) {
                    $localTime = $row->bucket_start->timezone($tz);
                    $key = $localTime->format('Y-m-d H:i');
                    $buckets[$key]['label'] = $localTime->format($format);
                    $buckets[$key]['time'] = $localTime;
                    $buckets[$key]['ifaces'][$row->interface_name] = [
                        'rx' => $row->avg_rx_bps,
                        'tx' => $row->avg_tx_bps,
                    ];
                }

                foreach ($buckets as $bucket) {
                    $win = $makeBucketWindow($bucket['time']);
                    $labels[] = $bucket['label'];
                    $rx[] = array_sum(array_column($bucket['ifaces'], 'rx'));
                    $tx[] = array_sum(array_column($bucket['ifaces'], 'tx'));
                    $bucketsMeta[] = [
                        'start' => $win['start'],
                        'end' => $win['end'],
                        'label' => $bucket['label'],
                        'range_label' => $win['range_label'],
                    ];
                }
            }
        }

        $peak = max(array_merge([0], $rx, $tx));
        $useMbps = $peak >= 1_000_000;

        return [
            'labels' => $labels,
            'rx_bps' => $rx,
            'tx_bps' => $tx,
            'buckets' => $bucketsMeta,
            'unit' => $useMbps ? 'Mbps' : 'Kbps',
            'divisor' => $useMbps ? 1_000_000 : 1_000,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function extractRouterInterfaces(Request $request): array
    {
        $raw = $request->query('router_interfaces');
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $routerId => $iface) {
            if (is_numeric($routerId) && is_string($iface) && trim($iface) !== '') {
                $result[(int) $routerId] = trim($iface);
            }
        }

        return $result;
    }

    private function sanitizeRange(string $range): string
    {
        return in_array($range, ['live', '1h', '24h', '7d', '30d'], true) ? $range : 'live';
    }
}
