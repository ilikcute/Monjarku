<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\IspLinkCheck;
use App\Services\ActiveRouterResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IspMonitorController extends Controller
{
    public function __construct(private readonly ActiveRouterResolver $routerResolver) {}

    public function index(Request $request): Response
    {
        $routers = $this->routerResolver->resolveRouters($request);
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        if ($routers->isEmpty()) {
            return Inertia::render('Isp/Index', [
                'primaryTarget' => '-',
                'selectedChartRouterId' => null,
                'selectedChartTarget' => null,
                'targets' => [],
                'chart' => ['labels' => [], 'latency' => [], 'packet_loss' => []],
                'outages' => [],
                'pinnedDevices' => [],
            ]);
        }

        $routerIds = $routers->pluck('id')->all();
        $since24h = now()->subDay();

        // Batch-load latest check & 24h uptime/flapping aggregates in 2 queries instead of hydrating thousands of rows per target.
        $latestIds = IspLinkCheck::query()
            ->selectRaw('MAX(id) as max_id')
            ->whereIn('router_id', $routerIds)
            ->groupBy('router_id', 'target')
            ->pluck('max_id');

        $latestByKey = $latestIds->isNotEmpty()
            ? IspLinkCheck::query()
                ->whereIn('id', $latestIds)
                ->get()
                ->keyBy(fn (IspLinkCheck $c) => "{$c->router_id}|{$c->target}")
            : collect();

        $uptimeByKey = IspLinkCheck::query()
            ->selectRaw(
                "router_id, target, COUNT(*) as total, SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) as up_count, ".
                "SUM(CASE WHEN status = 'down' OR packet_loss_percent > 0 THEN 1 ELSE 0 END) as loss_events, ".
                'AVG(packet_loss_percent) as avg_loss'
            )
            ->whereIn('router_id', $routerIds)
            ->where('checked_at', '>=', $since24h)
            ->groupBy('router_id', 'target')
            ->toBase()
            ->get()
            ->keyBy(fn ($row) => "{$row->router_id}|{$row->target}");

        $targets = [];
        foreach ($routers as $router) {
            $targetNames = $router->isp_ping_targets ?: ['8.8.8.8'];
            foreach ($targetNames as $target) {
                $key = "{$router->id}|{$target}";
                /** @var IspLinkCheck|null $latest */
                $latest = $latestByKey->get($key);
                $stats = $uptimeByKey->get($key);

                $total = (int) ($stats->total ?? 0);
                $upCount = (int) ($stats->up_count ?? 0);
                $lossEvents24h = (int) ($stats->loss_events ?? 0);
                $avgLoss24h = $total > 0 ? round((float) ($stats->avg_loss ?? 0), 1) : 0.0;
                $rawStatus = $latest?->status ?? 'unknown';
                $latestLoss = $latest?->packet_loss_percent ?? 0;
                $latestFailures = $latest?->consecutive_failures ?? 0;

                $health = match (true) {
                    $rawStatus === 'down' => 'down',
                    $rawStatus === 'up' && ($latestLoss > 0 || $latestFailures > 0 || $lossEvents24h >= 3) => 'unstable',
                    $rawStatus === 'up' => 'up',
                    default => 'unknown',
                };

                $targets[] = [
                    'router_id' => $router->id,
                    'router_name' => $router->name,
                    'target' => $target,
                    'status' => $rawStatus,
                    'health' => $health,
                    'latency_ms' => $latest?->latency_ms,
                    'packet_loss_percent' => $latestLoss,
                    'consecutive_failures' => $latestFailures,
                    'loss_events_24h' => $lossEvents24h,
                    'avg_loss_24h' => $avgLoss24h,
                    'uptime_24h_percent' => $total > 0 ? round(($upCount / $total) * 100, 2) : null,
                    'checked_at' => $latest?->checked_at?->timezone($tz)->format('H:i:s, d M Y') ?? '-',
                ];
            }
        }

        // Allow choosing any active router + target for the 24h chart (defaults to first router's first target).
        $reqRouterId = $request->integer('chart_router_id');
        $reqTarget = trim((string) $request->query('chart_target', ''));
        $selectedTargetRow = collect($targets)->first(
            fn (array $t) => $t['router_id'] === $reqRouterId && $t['target'] === $reqTarget
        ) ?? $targets[0];

        $chartRouterId = (int) $selectedTargetRow['router_id'];
        $chartTarget = (string) $selectedTargetRow['target'];
        $chartRouterName = (string) $selectedTargetRow['router_name'];

        $history = IspLinkCheck::query()
            ->select(['checked_at', 'latency_ms', 'packet_loss_percent'])
            ->where('router_id', $chartRouterId)
            ->where('target', $chartTarget)
            ->where('checked_at', '>=', $since24h)
            ->orderBy('checked_at')
            ->get();

        // Include both full DOWN outages and partial packet-loss / flapping events so Starlink-style instability is visible.
        $outages = IspLinkCheck::query()
            ->with('router:id,name')
            ->whereIn('router_id', $routerIds)
            ->where(fn ($q) => $q->where('status', 'down')->orWhere('packet_loss_percent', '>', 0))
            ->orderByDesc('checked_at')
            ->limit(60)
            ->get()
            ->map(fn (IspLinkCheck $c) => [
                'id' => $c->id,
                'router_name' => $c->router?->name ?? '-',
                'target' => $c->target,
                'status' => $c->status,
                'severity_label' => $c->status === 'down' ? 'Putus (DOWN)' : 'Tidak Stabil / Loss',
                'latency_ms' => $c->latency_ms,
                'packet_loss_percent' => $c->packet_loss_percent,
                'consecutive_failures' => $c->consecutive_failures,
                'checked_at' => $c->checked_at->timezone($tz)->format('H:i:s, d M Y'),
            ])
            ->all();

        $pinnedDevices = Device::query()
            ->with('router:id,name')
            ->whereIn('router_id', $routerIds)
            ->whereNotNull('isp_pin_list')
            ->orderBy('router_id')
            ->orderBy('isp_pin_list')
            ->orderBy('ip_address')
            ->get()
            ->map(fn (Device $d) => [
                'id' => $d->id,
                'router_name' => $d->router?->name ?? '-',
                'ip_address' => $d->ip_address,
                'display_name' => $d->displayName(),
                'isp_pin_list' => $d->isp_pin_list,
                'simple_queue_group' => $d->simple_queue_group,
                'is_online' => $d->is_online,
            ])
            ->all();

        return Inertia::render('Isp/Index', [
            'primaryTarget' => $routers->count() > 1 ? "{$chartRouterName} — {$chartTarget}" : $chartTarget,
            'selectedChartRouterId' => $chartRouterId,
            'selectedChartTarget' => $chartTarget,
            'targets' => $targets,
            'chart' => [
                'labels' => $history->map(fn (IspLinkCheck $c) => $c->checked_at->timezone($tz)->format('H:i'))->all(),
                'latency' => $history->map(fn (IspLinkCheck $c) => $c->latency_ms ?? 0)->all(),
                'packet_loss' => $history->map(fn (IspLinkCheck $c) => $c->packet_loss_percent)->all(),
            ],
            'outages' => $outages,
            'pinnedDevices' => $pinnedDevices,
        ]);
    }
}
