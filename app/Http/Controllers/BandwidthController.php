<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DnsBypassEvent;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Services\ActiveRouterResolver;
use App\Services\AuditLogger;
use App\Services\BandwidthCalculator;
use App\Services\TrafficWindowService;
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
        private readonly TrafficWindowService $windowService,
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

        $customWindow = $this->resolveCustomWindow($request);
        $startAt = $customWindow ? $customWindow['start_utc'] : null;
        $endAt = $customWindow ? $customWindow['end_utc'] : null;

        $topUsers = $routers->isNotEmpty()
            ? ($customWindow
                ? $this->windowService->topUsers($routers, $startAt, $endAt, $limit)
                : $this->buildTopUsers($routers, $range, $limit))
            : [];

        $categoryUsage = $routers->isNotEmpty()
            ? $this->windowService->categories(
                $routers,
                $startAt ?? ($range === 'live' ? Carbon::now()->subHour() : $this->rangeStart($range)),
                $endAt
            )
            : [];

        $bypassEvents = $routers->isNotEmpty() ? $this->buildDnsBypass($routers) : [];
        $topDomains = ($routers->isNotEmpty() && $customWindow)
            ? $this->windowService->topDomains($routers, $startAt, $endAt, $limit)
            : [];

        /** @var Collection<int, ServiceCategory> $categoryRows */
        $categoryRows = ServiceCategory::query()
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get();

        $categories = $categoryRows->map(fn (ServiceCategory $c) => [
            'id' => $c->id,
            'slug' => $c->slug,
            'name' => $c->name,
            'color' => $c->color,
            'domain_patterns' => $c->domain_patterns ?? [],
            'firewall_rule_comment' => $c->firewall_rule_comment,
            'is_system' => $c->is_system,
            'is_active' => $c->is_active,
        ]);

        $singleRouter = $routers->count() === 1 ? $routers->first() : null;

        return Inertia::render('Bandwidth/Index', [
            'range' => $customWindow ? 'custom' : $range,
            'limit' => $limit,
            'activeRouterId' => is_numeric($request->query('router_id')) ? $singleRouter?->id : null,
            'activeRouterName' => $singleRouter ? $singleRouter->name : ($routers->isNotEmpty() ? "Semua MikroTik ({$routers->count()} Router)" : null),
            'customWindow' => $customWindow ? [
                'start' => $customWindow['start_iso'],
                'end' => $customWindow['end_iso'],
                'start_input' => $customWindow['start_input'],
                'end_input' => $customWindow['end_input'],
                'label' => $customWindow['label'],
            ] : null,
            'topUsers' => $topUsers,
            'topDomains' => $topDomains,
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
            /** @var Collection<int, Device> $devices */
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
                    'access_profile' => $d->access_profile ?: Device::PROFILE_NORMAL,
                    'access_profile_label' => $d->accessProfileLabel(),
                    'access_profile_reason' => $d->access_profile_reason,
                    'access_profile_schedule' => $d->access_profile_schedule ?: Device::SCHEDULE_ALWAYS,
                    'access_profile_enforced' => (bool) $d->access_profile_enforced,
                    'bandwidth_limit_up' => $d->bandwidth_limit_up,
                    'bandwidth_limit_down' => $d->bandwidth_limit_down,
                    'simple_queue_group' => $d->simple_queue_group,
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

        return $this->windowService->topUsers($routers, $this->rangeStart($range), null, $limit);
    }

    /**
     * @return array{start_utc: Carbon, end_utc: Carbon, start_iso: string, end_iso: string, start_input: string, end_input: string, label: string}|null
     */
    private function resolveCustomWindow(Request $request): ?array
    {
        $rawStart = $request->query('start');
        $rawEnd = $request->query('end');

        if (! is_string($rawStart) || trim($rawStart) === '') {
            return null;
        }

        try {
            $startUtc = $this->windowService->parseDateTime($rawStart);
            $endUtc = (is_string($rawEnd) && trim($rawEnd) !== '')
                ? $this->windowService->parseDateTime($rawEnd)
                : $startUtc->copy()->addHour()->subSecond();

            if ($endUtc->lt($startUtc)) {
                $endUtc = $startUtc->copy()->endOfMinute();
            }

            $tz = config('netwatch.timezone', 'Asia/Jakarta');
            $startLocal = $startUtc->copy()->timezone($tz);
            $endLocal = $endUtc->copy()->timezone($tz);

            return [
                'start_utc' => $startUtc,
                'end_utc' => $endUtc,
                'start_iso' => $startLocal->toIso8601String(),
                'end_iso' => $endLocal->toIso8601String(),
                'start_input' => $startLocal->format('Y-m-d\TH:i'),
                'end_input' => $endLocal->format('Y-m-d\TH:i'),
                'label' => $this->windowService->formatWindowLabel($startUtc, $endUtc),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  Collection<int, Router>  $routers
     * @return array<int, array<string, mixed>>
     */
    private function buildDnsBypass(Collection $routers): array
    {
        /** @var Collection<int, DnsBypassEvent> $events */
        $events = DnsBypassEvent::query()
            ->with(['device', 'router:id,name'])
            ->whereIn('router_id', $routers->pluck('id')->all())
            ->orderByDesc('last_detected_at')
            ->limit(50)
            ->get();

        return $events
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
            '1h' => Carbon::now()->subHour(),
            '7d' => Carbon::now()->subDays(7),
            '30d' => Carbon::now()->subDays(30),
            default => Carbon::now()->subDay(),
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
