<?php

namespace App\Http\Controllers;

use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\DomainActivity;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Services\ActiveRouterResolver;
use App\Services\AuditLogger;
use App\Services\BandwidthCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class BandwidthController extends Controller
{
    public function __construct(
        private readonly BandwidthCalculator $calculator,
        private readonly AuditLogger $audit,
        private readonly ActiveRouterResolver $routerResolver,
    ) {}

    public function index(Request $request): Response
    {
        $routers = $this->routerResolver->resolveRouters($request);
        $range = in_array($request->query('range'), ['live', '1h', '24h', '7d', '30d'], true)
            ? (string) $request->query('range')
            : 'live';
        $limit = in_array((int) $request->query('limit', 10), [10, 25, 50], true)
            ? (int) $request->query('limit', 10)
            : 10;

        $topUsers = $routers->isNotEmpty() ? $this->buildTopUsers($routers, $range, $limit) : [];
        $categoryUsage = $routers->isNotEmpty() ? $this->buildCategoryUsage($routers, $range) : [];
        $bypassEvents = $routers->isNotEmpty() ? $this->buildDnsBypass($routers) : [];

        $categories = ServiceCategory::query()
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get()
            ->map(fn (ServiceCategory $c) => [
                'id' => $c->id,
                'slug' => $c->slug,
                'name' => $c->name,
                'color' => $c->color,
                'domain_patterns' => $c->domain_patterns ?? [],
                'firewall_rule_comment' => $c->firewall_rule_comment,
                'is_system' => $c->is_system,
                'is_active' => $c->is_active,
            ]);

        return Inertia::render('Bandwidth/Index', [
            'range' => $range,
            'limit' => $limit,
            'topUsers' => $topUsers,
            'categoryUsage' => $categoryUsage,
            'categories' => $categories,
            'dnsBypassEvents' => $bypassEvents,
            'technicianMaxBlockMinutes' => (int) ($routers->min('technician_max_block_minutes') ?? 60),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        Gate::authorize('manage-categories');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'domain_patterns' => ['nullable', 'string', 'max:2000'],
            'firewall_rule_comment' => ['nullable', 'string', 'max:120'],
        ]);

        $patterns = $this->parsePatterns($data['domain_patterns'] ?? '');
        $slug = Str::slug($data['name']);
        if (ServiceCategory::where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(4));
        }

        $category = ServiceCategory::create([
            'slug' => $slug,
            'name' => $data['name'],
            'color' => $data['color'],
            'domain_patterns' => $patterns,
            'firewall_rule_comment' => $data['firewall_rule_comment'] ?: null,
            'is_system' => false,
            'is_active' => true,
        ]);

        $this->audit->record(
            actor: $request->user(),
            action: 'create_service_category',
            targetType: 'service_category',
            targetLabel: $category->name,
            afterState: ['domain_patterns' => $patterns],
        );

        return back()->with('success', "Kategori layanan \"{$category->name}\" berhasil ditambahkan.");
    }

    public function updateCategory(Request $request, ServiceCategory $serviceCategory): RedirectResponse
    {
        Gate::authorize('manage-categories');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'domain_patterns' => ['nullable', 'string', 'max:2000'],
            'firewall_rule_comment' => ['nullable', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
        ]);

        $before = ['name' => $serviceCategory->name, 'domain_patterns' => $serviceCategory->domain_patterns];
        $patterns = $this->parsePatterns($data['domain_patterns'] ?? '');

        $serviceCategory->update([
            'name' => $data['name'],
            'color' => $data['color'],
            'domain_patterns' => $patterns,
            'firewall_rule_comment' => $data['firewall_rule_comment'] ?: null,
            'is_active' => $data['is_active'],
        ]);

        $this->audit->record(
            actor: $request->user(),
            action: 'update_service_category',
            targetType: 'service_category',
            targetLabel: $serviceCategory->name,
            beforeState: $before,
            afterState: ['name' => $serviceCategory->name, 'domain_patterns' => $patterns],
        );

        return back()->with('success', "Kategori \"{$serviceCategory->name}\" berhasil diperbarui.");
    }

    public function destroyCategory(Request $request, ServiceCategory $serviceCategory): RedirectResponse
    {
        Gate::authorize('manage-categories');

        if ($serviceCategory->is_system) {
            return back()->with('error', 'Kategori bawaan sistem tidak dapat dihapus.');
        }

        $name = $serviceCategory->name;
        $serviceCategory->delete();

        $this->audit->record(
            actor: $request->user(),
            action: 'delete_service_category',
            targetType: 'service_category',
            targetLabel: $name,
        );

        return back()->with('success', "Kategori \"{$name}\" berhasil dihapus.");
    }

    /**
     * @param  Collection<int, Router>  $routers
     * @return array<int, array<string, mixed>>
     */
    private function buildTopUsers(Collection $routers, string $range, int $limit): array
    {
        $routerIds = $routers->pluck('id')->all();

        if ($range === 'live') {
            $devices = Device::query()
                ->with('router:id,name')
                ->whereIn('router_id', $routerIds)
                ->where('is_online', true)
                ->orderByRaw('(current_rx_bps + current_tx_bps) DESC')
                ->limit($limit)
                ->get();

            $grand = max(1, (int) $devices->sum(fn (Device $d) => $d->current_rx_bps + $d->current_tx_bps));

            return $devices->map(function (Device $d) use ($grand): array {
                $total = $d->current_rx_bps + $d->current_tx_bps;

                return [
                    'device_id' => $d->id,
                    'router_name' => $d->router?->name ?? '-',
                    'name' => $d->displayName(),
                    'ip_address' => $d->ip_address,
                    'is_protected' => $d->is_protected,
                    'is_blocked' => $d->is_blocked,
                    'bandwidth_limit_up' => $d->bandwidth_limit_up,
                    'bandwidth_limit_down' => $d->bandwidth_limit_down,
                    'download_value' => $d->current_rx_bps,
                    'upload_value' => $d->current_tx_bps,
                    'total_value' => $total,
                    'download_formatted' => $this->calculator->formatRate($d->current_rx_bps),
                    'upload_formatted' => $this->calculator->formatRate($d->current_tx_bps),
                    'total_formatted' => $this->calculator->formatRate($total),
                    'percent' => round(($total / $grand) * 100, 1),
                ];
            })->all();
        }

        $since = $this->rangeStart($range);
        $rows = DeviceTrafficSample::query()
            ->selectRaw('device_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes')
            ->whereIn('router_id', $routerIds)
            ->where('recorded_at', '>=', $since)
            ->groupBy('device_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->limit($limit)
            ->get();

        $devicesMap = Device::with('router:id,name')->whereIn('id', $rows->pluck('device_id'))->get()->keyBy('id');
        $grand = max(1, (int) $rows->sum(fn ($r) => (int) $r->rx_bytes + (int) $r->tx_bytes));

        return $rows->map(function ($row) use ($devicesMap, $grand): array {
            /** @var Device|null $d */
            $d = $devicesMap->get($row->device_id);
            $rx = (int) $row->rx_bytes;
            $tx = (int) $row->tx_bytes;
            $total = $rx + $tx;

            return [
                'device_id' => $row->device_id,
                'router_name' => $d?->router?->name ?? '-',
                'name' => $d ? $d->displayName() : "Device #{$row->device_id}",
                'ip_address' => $d?->ip_address ?? '-',
                'is_protected' => $d?->is_protected ?? false,
                'is_blocked' => $d?->is_blocked ?? false,
                'bandwidth_limit_up' => $d?->bandwidth_limit_up,
                'bandwidth_limit_down' => $d?->bandwidth_limit_down,
                'download_value' => $rx,
                'upload_value' => $tx,
                'total_value' => $total,
                'download_formatted' => $this->calculator->formatBytes($rx),
                'upload_formatted' => $this->calculator->formatBytes($tx),
                'total_formatted' => $this->calculator->formatBytes($total),
                'percent' => round(($total / $grand) * 100, 1),
            ];
        })->all();
    }

    /**
     * Build category usage summary including per-category IP/device drill-down (FR-08).
     *
     * @param  Collection<int, Router>  $routers
     * @return array<int, array<string, mixed>>
     */
    private function buildCategoryUsage(Collection $routers, string $range): array
    {
        $routerIds = $routers->pluck('id')->all();
        $since = $range === 'live' ? now()->subHour() : $this->rangeStart($range);
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        $rows = CategoryTrafficSample::query()
            ->selectRaw('service_category_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes')
            ->whereIn('router_id', $routerIds)
            ->where('recorded_at', '>=', $since)
            ->groupBy('service_category_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->get();

        // Batch per-device totals per category (no N+1 queries).
        $deviceSampleRows = CategoryTrafficSample::query()
            ->selectRaw('service_category_id, device_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes, MAX(recorded_at) as last_seen_at')
            ->whereIn('router_id', $routerIds)
            ->whereNotNull('device_id')
            ->where('recorded_at', '>=', $since)
            ->groupBy('service_category_id', 'device_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->get();

        // Batch domain activities per category + device so admin sees which domains each IP accessed.
        $domainRows = DomainActivity::query()
            ->select(['service_category_id', 'device_id', 'domain', 'rx_bytes', 'tx_bytes', 'last_seen_at'])
            ->whereIn('router_id', $routerIds)
            ->whereNotNull('service_category_id')
            ->where('last_seen_at', '>=', $since)
            ->orderByDesc('last_seen_at')
            ->get();

        $domainsByCatDev = [];
        $activityTotalsByCatDev = [];
        foreach ($domainRows as $act) {
            $key = "{$act->service_category_id}|{$act->device_id}";
            if (! isset($domainsByCatDev[$key])) {
                $domainsByCatDev[$key] = [];
            }
            if (! in_array($act->domain, $domainsByCatDev[$key], true)) {
                $domainsByCatDev[$key][] = $act->domain;
            }
            if (! isset($activityTotalsByCatDev[$key])) {
                $activityTotalsByCatDev[$key] = [
                    'service_category_id' => $act->service_category_id,
                    'device_id' => $act->device_id,
                    'rx_bytes' => 0,
                    'tx_bytes' => 0,
                    'last_seen_at' => $act->last_seen_at,
                ];
            }
            $activityTotalsByCatDev[$key]['rx_bytes'] += $act->rx_bytes;
            $activityTotalsByCatDev[$key]['tx_bytes'] += $act->tx_bytes;
        }

        // Merge device entries from CategoryTrafficSample and DomainActivity.
        $mergedPerCat = [];
        $allDeviceIds = [];

        foreach ($deviceSampleRows as $row) {
            $catId = (int) $row->service_category_id;
            $devId = (int) $row->device_id;
            $allDeviceIds[$devId] = true;
            $mergedPerCat[$catId][$devId] = [
                'rx_bytes' => (int) $row->rx_bytes,
                'tx_bytes' => (int) $row->tx_bytes,
                'last_seen_at' => $row->last_seen_at ? Carbon::parse($row->last_seen_at) : null,
            ];
        }

        foreach ($activityTotalsByCatDev as $item) {
            $catId = (int) $item['service_category_id'];
            $devId = (int) $item['device_id'];
            $allDeviceIds[$devId] = true;
            if (! isset($mergedPerCat[$catId][$devId])) {
                $mergedPerCat[$catId][$devId] = [
                    'rx_bytes' => (int) $item['rx_bytes'],
                    'tx_bytes' => (int) $item['tx_bytes'],
                    'last_seen_at' => $item['last_seen_at'],
                ];
            }
        }

        $devicesMap = $allDeviceIds !== []
            ? Device::with('router:id,name')->whereIn('id', array_keys($allDeviceIds))->get()->keyBy('id')
            : collect();

        $catIds = array_values(array_unique(array_merge(
            $rows->pluck('service_category_id')->map(fn ($id) => (int) $id)->all(),
            array_keys($mergedPerCat)
        )));
        $catMap = ServiceCategory::whereIn('id', $catIds)->get()->keyBy('id');

        $totalsByCat = [];
        foreach ($rows as $row) {
            $totalsByCat[(int) $row->service_category_id] = [
                'rx_bytes' => (int) $row->rx_bytes,
                'tx_bytes' => (int) $row->tx_bytes,
            ];
        }
        foreach ($mergedPerCat as $catId => $devList) {
            if (! isset($totalsByCat[$catId])) {
                $totalsByCat[$catId] = [
                    'rx_bytes' => array_sum(array_column($devList, 'rx_bytes')),
                    'tx_bytes' => array_sum(array_column($devList, 'tx_bytes')),
                ];
            }
        }

        uasort($totalsByCat, fn ($a, $b) => ($b['rx_bytes'] + $b['tx_bytes']) <=> ($a['rx_bytes'] + $a['tx_bytes']));
        $grand = max(1, array_sum(array_map(fn ($t) => $t['rx_bytes'] + $t['tx_bytes'], $totalsByCat)));

        $result = [];
        foreach ($totalsByCat as $catId => $totals) {
            $cat = $catMap->get($catId);
            $rx = $totals['rx_bytes'];
            $tx = $totals['tx_bytes'];
            $total = $rx + $tx;

            $catDevicesRaw = $mergedPerCat[$catId] ?? [];
            uasort($catDevicesRaw, fn ($a, $b) => ($b['rx_bytes'] + $b['tx_bytes']) <=> ($a['rx_bytes'] + $a['tx_bytes']));
            $catGrand = max(1, array_sum(array_map(fn ($d) => $d['rx_bytes'] + $d['tx_bytes'], $catDevicesRaw)));

            $devicesList = [];
            foreach ($catDevicesRaw as $devId => $stats) {
                /** @var Device|null $device */
                $device = $devicesMap->get($devId);
                $devTotal = $stats['rx_bytes'] + $stats['tx_bytes'];
                $domains = $domainsByCatDev["{$catId}|{$devId}"] ?? [];

                $devicesList[] = [
                    'device_id' => $devId,
                    'router_name' => $device?->router?->name ?? '-',
                    'name' => $device ? $device->displayName() : "Device #{$devId}",
                    'ip_address' => $device?->ip_address ?? '-',
                    'is_online' => $device?->is_online ?? false,
                    'is_protected' => $device?->is_protected ?? false,
                    'is_blocked' => $device?->is_blocked ?? false,
                    'bandwidth_limit_up' => $device?->bandwidth_limit_up,
                    'bandwidth_limit_down' => $device?->bandwidth_limit_down,
                    'download_bytes' => $stats['rx_bytes'],
                    'upload_bytes' => $stats['tx_bytes'],
                    'total_bytes' => $devTotal,
                    'download_formatted' => $this->calculator->formatBytes($stats['rx_bytes']),
                    'upload_formatted' => $this->calculator->formatBytes($stats['tx_bytes']),
                    'total_formatted' => $this->calculator->formatBytes($devTotal),
                    'percent' => round(($devTotal / $catGrand) * 100, 1),
                    'domains' => array_slice($domains, 0, 5),
                    'more_domains_count' => max(0, count($domains) - 5),
                    'last_seen_at' => $stats['last_seen_at']?->timezone($tz)->format('H:i, d M Y') ?? '-',
                ];
            }

            $result[] = [
                'id' => $catId,
                'name' => $cat?->name ?? 'Lainnya',
                'color' => $cat?->color ?? '#64748b',
                'total_bytes' => $total,
                'download_formatted' => $this->calculator->formatBytes($rx),
                'upload_formatted' => $this->calculator->formatBytes($tx),
                'total_formatted' => $this->calculator->formatBytes($total),
                'percent' => round(($total / $grand) * 100, 1),
                'device_count' => count($devicesList),
                'devices' => $devicesList,
            ];
        }

        return $result;
    }

    /**
     * @param  Collection<int, Router>  $routers
     * @return array<int, array<string, mixed>>
     */
    private function buildDnsBypass(Collection $routers): array
    {
        return DnsBypassEvent::query()
            ->with(['device', 'router:id,name'])
            ->whereIn('router_id', $routers->pluck('id')->all())
            ->orderByDesc('last_detected_at')
            ->limit(50)
            ->get()
            ->map(fn (DnsBypassEvent $e) => [
                'id' => $e->id,
                'router_name' => $e->router?->name ?? '-',
                'device_id' => $e->device_id,
                'device_name' => $e->device ? $e->device->displayName() : $e->source_ip,
                'source_ip' => $e->source_ip,
                'bypass_type' => $e->bypass_type,
                'bypass_label' => match ($e->bypass_type) {
                    DnsBypassEvent::TYPE_DOT => 'DNS-over-TLS (Port 853)',
                    DnsBypassEvent::TYPE_DOH => 'DNS-over-HTTPS (DoH)',
                    default => 'DNS Publik Langsung (Port 53)',
                },
                'target_info' => $e->target_info ?? '-',
                'hit_count' => $e->hit_count,
                'first_detected_at' => $e->first_detected_at?->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('H:i, d M Y'),
                'last_detected_at' => $e->last_detected_at?->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('H:i, d M Y'),
            ])
            ->all();
    }

    private function rangeStart(string $range): Carbon
    {
        return match ($range) {
            '1h' => now()->subHour(),
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            default => now()->subDay(),
        };
    }

    /**
     * @return array<int, string>
     */
    private function parsePatterns(string $raw): array
    {
        $parts = preg_split('/[\r\n,]+/', $raw) ?: [];

        return array_values(array_unique(array_filter(array_map(
            fn (string $p) => strtolower(trim($p)),
            $parts
        ))));
    }
}
