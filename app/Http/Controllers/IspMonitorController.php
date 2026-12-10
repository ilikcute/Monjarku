<?php

namespace App\Http\Controllers;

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
                'targets' => [],
                'chart' => ['labels' => [], 'latency' => [], 'packet_loss' => []],
                'outages' => [],
            ]);
        }

        $targets = [];
        foreach ($routers as $router) {
            $targetNames = $router->isp_ping_targets ?: ['8.8.8.8'];
            foreach ($targetNames as $target) {
                $latest = IspLinkCheck::query()
                    ->where('router_id', $router->id)
                    ->where('target', $target)
                    ->orderByDesc('checked_at')
                    ->orderByDesc('id')
                    ->first();

                $recent24h = IspLinkCheck::query()
                    ->where('router_id', $router->id)
                    ->where('target', $target)
                    ->where('checked_at', '>=', now()->subDay())
                    ->get();

                $total = max(1, $recent24h->count());
                $upCount = $recent24h->where('status', 'up')->count();

                $targets[] = [
                    'router_id' => $router->id,
                    'router_name' => $router->name,
                    'target' => $target,
                    'status' => $latest?->status ?? 'unknown',
                    'latency_ms' => $latest?->latency_ms,
                    'packet_loss_percent' => $latest?->packet_loss_percent ?? 0,
                    'consecutive_failures' => $latest?->consecutive_failures ?? 0,
                    'uptime_24h_percent' => round(($upCount / $total) * 100, 2),
                    'checked_at' => $latest?->checked_at?->timezone($tz)->format('H:i:s, d M Y') ?? '-',
                ];
            }
        }

        $primaryRouter = $routers->first();
        $primaryTarget = ($primaryRouter->isp_ping_targets ?: ['8.8.8.8'])[0];
        $history = IspLinkCheck::query()
            ->where('router_id', $primaryRouter->id)
            ->where('target', $primaryTarget)
            ->where('checked_at', '>=', now()->subDay())
            ->orderBy('checked_at')
            ->get();

        $outages = IspLinkCheck::query()
            ->with('router:id,name')
            ->whereIn('router_id', $routers->pluck('id')->all())
            ->where('status', 'down')
            ->orderByDesc('checked_at')
            ->limit(50)
            ->get()
            ->map(fn (IspLinkCheck $c) => [
                'id' => $c->id,
                'router_name' => $c->router?->name ?? '-',
                'target' => $c->target,
                'packet_loss_percent' => $c->packet_loss_percent,
                'consecutive_failures' => $c->consecutive_failures,
                'checked_at' => $c->checked_at->timezone($tz)->format('H:i:s, d M Y'),
            ])
            ->all();

        return Inertia::render('Isp/Index', [
            'primaryTarget' => $routers->count() > 1 ? "{$primaryRouter->name} — {$primaryTarget}" : $primaryTarget,
            'targets' => $targets,
            'chart' => [
                'labels' => $history->map(fn (IspLinkCheck $c) => $c->checked_at->timezone($tz)->format('H:i'))->all(),
                'latency' => $history->map(fn (IspLinkCheck $c) => $c->latency_ms ?? 0)->all(),
                'packet_loss' => $history->map(fn (IspLinkCheck $c) => $c->packet_loss_percent)->all(),
            ],
            'outages' => $outages,
        ]);
    }
}
