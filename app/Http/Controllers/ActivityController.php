<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DomainActivity;
use App\Models\ServiceCategory;
use App\Services\ActiveRouterResolver;
use App\Services\AuditLogger;
use App\Services\BandwidthCalculator;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ActivityController extends Controller
{
    public function __construct(
        private readonly BandwidthCalculator $calculator,
        private readonly AuditLogger $audit,
        private readonly ActiveRouterResolver $routerResolver,
    ) {}

    public function index(Request $request): Response
    {
        return $this->renderActivities($request, null);
    }

    /**
     * View domain activity for a specific user/device.
     * Always records an immutable audit log entry per FR-09 & FR-14.
     */
    public function showDevice(Request $request, Device $device): Response
    {
        $this->audit->record(
            actor: $request->user(),
            action: 'view_user_activity',
            targetType: 'device',
            targetLabel: "{$device->displayName()} [{$device->ip_address}]",
            notes: 'Membuka detail aktivitas domain perangkat (FR-09).',
        );

        return $this->renderActivities($request, $device);
    }

    private function renderActivities(Request $request, ?Device $selectedDevice): Response
    {
        $routers = $this->routerResolver->resolveRouters($request);
        $routerIds = $routers->pluck('id')->all();
        $range = in_array($request->query('range'), ['live', '1h', '24h', '7d', '30d'], true)
            ? (string) $request->query('range')
            : '24h';
        $domainFilter = trim((string) $request->query('domain', ''));
        $categoryId = $request->query('category_id') ? (int) $request->query('category_id') : null;
        $status = in_array($request->query('status'), ['active', 'ended'], true) ? (string) $request->query('status') : 'all';

        $query = DomainActivity::query()
            ->with(['device.router:id,name', 'serviceCategory'])
            ->when(! $selectedDevice && $routerIds !== [], fn ($q) => $q->whereIn('router_id', $routerIds))
            ->when($selectedDevice, fn ($q) => $q->where('device_id', $selectedDevice->id));

        if ($range === 'live') {
            $query->where('status', 'active');
        } else {
            $since = match ($range) {
                '1h' => now()->subHour(),
                '7d' => now()->subDays(7),
                '30d' => now()->subDays(30),
                default => now()->subDay(),
            };
            $query->where('last_seen_at', '>=', $since);
        }

        if ($domainFilter !== '') {
            $query->where('domain', 'like', "%{$domainFilter}%");
        }

        if ($categoryId) {
            $query->where('service_category_id', $categoryId);
        }

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        $activities = $query
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(function (DomainActivity $a) use ($tz): array {
                $durationSec = $a->durationSeconds();

                return [
                    'id' => $a->id,
                    'device_id' => $a->device_id,
                    'router_name' => $a->device?->router?->name ?? '-',
                    'device_name' => $a->device ? $a->device->displayName() : '-',
                    'device_ip' => $a->device?->ip_address ?? '-',
                    'device_protected' => $a->device?->is_protected ?? false,
                    'device_blocked' => $a->device?->is_blocked ?? false,
                    'device_dns_bypass' => $a->device?->dns_bypass_suspected ?? false,
                    'domain' => $a->domain,
                    'sample_targets' => $a->sample_targets,
                    'is_cdn_estimate' => $a->is_cdn_estimate,
                    'is_dns_unmonitored' => $a->is_dns_unmonitored,
                    'category_name' => $a->serviceCategory?->name ?? 'Lainnya',
                    'category_color' => $a->serviceCategory?->color ?? '#64748b',
                    'total_bytes' => $a->rx_bytes + $a->tx_bytes,
                    'download_formatted' => $this->calculator->formatBytes($a->rx_bytes),
                    'upload_formatted' => $this->calculator->formatBytes($a->tx_bytes),
                    'total_formatted' => $this->calculator->formatBytes($a->rx_bytes + $a->tx_bytes),
                    'rate_formatted' => $a->status === 'active'
                        ? $this->calculator->formatRate($a->rx_bps + $a->tx_bps)
                        : '-',
                    'started_at' => $a->started_at->timezone($tz)->format('H:i, d M'),
                    'started_at_ts' => $a->started_at->getTimestamp(),
                    'duration_seconds' => $durationSec,
                    'duration_formatted' => $this->formatDuration($durationSec),
                    'status' => $a->status,
                ];
            });

        $devices = Device::query()
            ->with('router:id,name')
            ->when($routerIds !== [], fn ($q) => $q->whereIn('router_id', $routerIds))
            ->orderBy('router_id')
            ->orderBy('ip_address')
            ->get()
            ->map(fn (Device $d) => [
                'id' => $d->id,
                'label' => $routers->count() > 1
                    ? "[{$d->router?->name}] {$d->displayName()} ({$d->ip_address})"
                    : "{$d->displayName()} ({$d->ip_address})",
                'ip_address' => $d->ip_address,
                'dns_bypass_suspected' => $d->dns_bypass_suspected,
            ]);

        return Inertia::render('Activities/Index', [
            'activities' => $activities,
            'devices' => $devices,
            'selectedDevice' => $selectedDevice ? [
                'id' => $selectedDevice->id,
                'name' => $selectedDevice->displayName(),
                'ip_address' => $selectedDevice->ip_address,
                'mac_address' => $selectedDevice->mac_address ?? '-',
                'is_protected' => $selectedDevice->is_protected,
                'is_blocked' => $selectedDevice->is_blocked,
                'dns_bypass_suspected' => $selectedDevice->dns_bypass_suspected,
                'bandwidth_limit_up' => $selectedDevice->bandwidth_limit_up,
                'bandwidth_limit_down' => $selectedDevice->bandwidth_limit_down,
            ] : null,
            'categories' => ServiceCategory::orderBy('name')->get(['id', 'name', 'color']),
            'filters' => [
                'range' => $range,
                'domain' => $domainFilter,
                'category_id' => $categoryId,
                'status' => $status,
            ],
            'technicianMaxBlockMinutes' => (int) ($routers->min('technician_max_block_minutes') ?? 60),
        ]);
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return "{$seconds} dtk";
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return "{$minutes} mnt";
        }
        $hours = intdiv($minutes, 60);
        $remMinutes = $minutes % 60;

        return $remMinutes > 0 ? "{$hours} jam {$remMinutes} mnt" : "{$hours} jam";
    }
}
