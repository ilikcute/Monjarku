<?php

namespace App\Http\Controllers;

use App\Contracts\MikroTikClient;
use App\Models\AlertRule;
use App\Models\NotificationSetting;
use App\Models\Router;
use App\Services\ActiveRouterResolver;
use App\Services\AuditLogger;
use App\Services\PollingService;
use App\Services\RouterOsScriptGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class RouterSettingController extends Controller
{
    public function __construct(
        private readonly MikroTikClient $client,
        private readonly PollingService $polling,
        private readonly AuditLogger $audit,
        private readonly RouterOsScriptGenerator $scriptGenerator,
        private readonly ActiveRouterResolver $routerResolver,
    ) {}

    /**
     * Switch active monitoring context between 'all' (simultaneous multi-router) or a single router ID.
     */
    public function switchActive(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'selection' => ['required', 'string', 'max:20'],
        ]);

        $this->routerResolver->setSelection($request, $data['selection']);

        return back();
    }

    public function edit(Request $request): Response
    {
        Gate::authorize('manage-router');

        $allRouters = Router::query()
            ->withCount(['devices', 'devices as online_devices_count' => fn ($q) => $q->where('is_online', true)])
            ->orderBy('id')
            ->get();

        $selectedId = $request->query('router_id') ? (int) $request->query('router_id') : null;
        $selectedRouter = ($selectedId ? $allRouters->firstWhere('id', $selectedId) : null)
            ?? $allRouters->first()
            ?? new Router([
                'name' => 'MikroTik Utama Kantor',
                'host' => '192.168.88.1',
                'port' => 8728,
                'use_ssl' => false,
                'wan_interface' => 'ether1',
                'wan_capacity_mbps' => 100,
                'monitored_interfaces' => ['ether1'],
                'isp_ping_targets' => ['8.8.8.8', '1.1.1.1'],
                'connection_read_limit' => 500,
                'polling_interval_seconds' => 60,
                'session_timeout_minutes' => 5,
                'technician_max_block_minutes' => 60,
                'raw_retention_days' => 30,
                'aggregate_retention_months' => 12,
                'is_active' => true,
            ]);

        $detectedServerIp = $this->detectLanServerIp($request);
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        return Inertia::render('Settings/Router', [
            'routers' => $allRouters->map(fn (Router $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'host' => $r->host,
                'port' => $r->port,
                'use_ssl' => $r->use_ssl,
                'status' => $r->status ?? 'unknown',
                'is_active' => $r->is_active,
                'has_read_credentials' => $r->hasReadCredentials(),
                'has_write_credentials' => $r->hasWriteCredentials(),
                'cpu_load' => $r->cpu_load,
                'routeros_version' => $r->routeros_version,
                'devices_count' => $r->devices_count,
                'online_devices_count' => $r->online_devices_count,
                'last_polled_at' => $r->last_polled_at?->timezone($tz)->format('H:i:s, d M Y'),
                'last_error' => $r->last_error,
            ])->values()->all(),
            'router' => $this->formatRouterForm($selectedRouter, $tz),
            'detectedServerIp' => $detectedServerIp,
            'setupScript' => $this->scriptGenerator->generate($selectedRouter, $detectedServerIp),
            'testResults' => session('router_test_results'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-router');

        $data = $this->validateRouter($request);
        $payload = $this->buildPayload($data, isNew: true);
        $router = Router::create($payload);

        $this->seedRouterDefaults($router);

        $this->audit->record(
            actor: $request->user(),
            action: 'create_router',
            targetType: 'router',
            targetLabel: "{$router->name} ({$router->host}:{$router->port})",
            afterState: [
                'name' => $router->name,
                'host' => $router->host,
                'port' => $router->port,
                'use_ssl' => $router->use_ssl,
                'wan_interface' => $router->wan_interface,
                'wan_capacity_mbps' => $router->wan_capacity_mbps,
                'is_active' => $router->is_active,
            ],
        );

        return redirect()
            ->route('settings.router', ['router_id' => $router->id])
            ->with('success', "Router \"{$router->name}\" berhasil ditambahkan. Klik Tes Koneksi untuk memverifikasi.");
    }

    public function update(Request $request, ?Router $router = null): RedirectResponse
    {
        Gate::authorize('manage-router');

        $data = $this->validateRouter($request);
        $router = $router ?? Router::query()->orderBy('id')->first() ?? new Router(['is_active' => true]);

        $before = $router->exists ? [
            'name' => $router->name,
            'host' => $router->host,
            'port' => $router->port,
            'use_ssl' => $router->use_ssl,
            'wan_interface' => $router->wan_interface,
            'wan_capacity_mbps' => $router->wan_capacity_mbps,
            'is_active' => $router->is_active,
        ] : null;

        $payload = $this->buildPayload($data, isNew: ! $router->exists);
        $router->fill($payload)->save();

        if (! $before) {
            $this->seedRouterDefaults($router);
        }

        // Never store credentials in audit logs.
        $this->audit->record(
            actor: $request->user(),
            action: 'update_router_settings',
            targetType: 'router',
            targetLabel: "{$router->name} ({$router->host}:{$router->port})",
            beforeState: $before,
            afterState: [
                'name' => $router->name,
                'host' => $router->host,
                'port' => $router->port,
                'use_ssl' => $router->use_ssl,
                'wan_interface' => $router->wan_interface,
                'wan_capacity_mbps' => $router->wan_capacity_mbps,
                'is_active' => $router->is_active,
                'read_credentials_updated' => filled($data['read_username'] ?? null) || filled($data['read_password'] ?? null),
                'write_credentials_updated' => filled($data['write_username'] ?? null) || filled($data['write_password'] ?? null),
            ],
        );

        return redirect()
            ->route('settings.router', ['router_id' => $router->id])
            ->with('success', "Konfigurasi router \"{$router->name}\" berhasil disimpan terenkripsi.");
    }

    public function destroy(Request $request, Router $router): RedirectResponse
    {
        Gate::authorize('manage-router');

        if (Router::count() <= 1) {
            return back()->with('error', 'Minimal 1 router harus tetap ada di sistem.');
        }

        $label = "{$router->name} ({$router->host}:{$router->port})";
        $router->delete();

        $this->audit->record(
            actor: $request->user(),
            action: 'delete_router',
            targetType: 'router',
            targetLabel: $label,
        );

        return redirect()
            ->route('settings.router')
            ->with('success', "Router \"{$label}\" berhasil dihapus.");
    }

    public function testConnection(Request $request, ?Router $router = null): RedirectResponse
    {
        Gate::authorize('manage-router');

        $router = $router ?? Router::query()->orderBy('id')->firstOrFail();

        $read = $this->client->testConnection($router, 'read');
        $write = $this->client->testConnection($router, 'write');

        return redirect()
            ->route('settings.router', ['router_id' => $router->id])
            ->with('router_test_results', [
                'router_id' => $router->id,
                'router_name' => $router->name,
                'read' => $read,
                'write' => $write,
                'tested_at' => now()->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('H:i:s'),
            ]);
    }

    public function pollNow(Request $request, ?Router $router = null): RedirectResponse
    {
        Gate::authorize('manage-router');

        $router = $router ?? Router::query()->orderBy('id')->firstOrFail();
        $result = $this->polling->pollRouter($router);

        if ($result['ok']) {
            return redirect()
                ->route('settings.router', ['router_id' => $router->id])
                ->with('success', "Siklus polling MikroTik \"{$router->name}\" berhasil dijalankan.");
        }

        return redirect()
            ->route('settings.router', ['router_id' => $router->id])
            ->with('error', "Polling \"{$router->name}\" gagal: ".($result['error'] ?? 'Router tidak terjangkau.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRouter(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'host' => ['required', 'string', 'max:255', 'regex:/^[a-zA-Z0-9.-]+$/'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'use_ssl' => ['required', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'read_username' => ['nullable', 'string', 'max:100'],
            'read_password' => ['nullable', 'string', 'max:200'],
            'write_username' => ['nullable', 'string', 'max:100'],
            'write_password' => ['nullable', 'string', 'max:200'],
            'wan_interface' => ['required', 'string', 'max:500'],
            'wan_capacity_mbps' => ['required', 'integer', 'min:1', 'max:100000'],
            'monitored_interfaces' => ['nullable', 'string', 'max:1000'],
            'isp_ping_targets' => ['required', 'string', 'max:300'],
            'connection_read_limit' => ['required', 'integer', 'min:50', 'max:5000'],
            'polling_interval_seconds' => ['required', 'integer', 'min:30', 'max:300'],
            'session_timeout_minutes' => ['required', 'integer', 'min:1', 'max:60'],
            'technician_max_block_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'raw_retention_days' => ['required', 'integer', 'min:7', 'max:365'],
            'aggregate_retention_months' => ['required', 'integer', 'min:1', 'max:60'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function buildPayload(array $data, bool $isNew): array
    {
        $wanInterfaces = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) $data['wan_interface'])
        ))));
        $monitored = array_values(array_unique(array_merge(
            $wanInterfaces,
            array_filter(array_map('trim', explode(',', (string) ($data['monitored_interfaces'] ?? ''))))
        )));

        $pingTargets = array_values(array_unique(array_filter(array_map(
            'trim',
            explode(',', (string) $data['isp_ping_targets'])
        ))));

        $payload = [
            'name' => $data['name'],
            'host' => $data['host'],
            'port' => $data['port'],
            'use_ssl' => $data['use_ssl'],
            'wan_interface' => implode(',', $wanInterfaces ?: ['ether1']),
            'wan_capacity_mbps' => $data['wan_capacity_mbps'],
            'monitored_interfaces' => $monitored ?: ['ether1'],
            'isp_ping_targets' => $pingTargets ?: ['8.8.8.8'],
            'connection_read_limit' => $data['connection_read_limit'],
            'polling_interval_seconds' => $data['polling_interval_seconds'],
            'session_timeout_minutes' => $data['session_timeout_minutes'],
            'technician_max_block_minutes' => $data['technician_max_block_minutes'],
            'raw_retention_days' => $data['raw_retention_days'],
            'aggregate_retention_months' => $data['aggregate_retention_months'],
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ];

        if ($isNew) {
            $payload['status'] = 'unknown';
        }

        // Only overwrite encrypted credentials when supplied.
        foreach (['read_username', 'read_password', 'write_username', 'write_password'] as $field) {
            if (filled($data[$field] ?? null)) {
                $payload[$field] = $data[$field];
            }
        }

        return $payload;
    }

    private function seedRouterDefaults(Router $router): void
    {
        NotificationSetting::firstOrCreate(
            ['router_id' => $router->id],
            [
                'telegram_enabled' => false,
                'daily_report_enabled' => false,
                'daily_report_time' => '08:00',
                'weekly_report_enabled' => false,
                'weekly_report_day' => 1,
            ]
        );

        $rules = [
            ['name' => 'Bandwidth WAN Hampir Penuh', 'metric_type' => AlertRule::METRIC_WAN_BANDWIDTH, 'threshold_value' => 85, 'duration_minutes' => 3, 'cooldown_minutes' => 15],
            ['name' => 'Link ISP Terputus', 'metric_type' => AlertRule::METRIC_ISP_DOWN, 'threshold_value' => 3, 'duration_minutes' => 1, 'cooldown_minutes' => 15],
            ['name' => 'Router MikroTik Tidak Terjangkau', 'metric_type' => AlertRule::METRIC_ROUTER_OFFLINE, 'threshold_value' => 1, 'duration_minutes' => 1, 'cooldown_minutes' => 15],
            ['name' => 'User Melebihi Batas Bandwidth', 'metric_type' => AlertRule::METRIC_USER_BANDWIDTH, 'threshold_value' => 25, 'duration_minutes' => 2, 'cooldown_minutes' => 15],
            ['name' => 'CPU Router Tinggi', 'metric_type' => AlertRule::METRIC_ROUTER_CPU, 'threshold_value' => 80, 'duration_minutes' => 2, 'cooldown_minutes' => 15],
            ['name' => 'Deteksi Bypass DNS', 'metric_type' => AlertRule::METRIC_DNS_BYPASS, 'threshold_value' => 1, 'duration_minutes' => 1, 'cooldown_minutes' => 30],
            ['name' => 'Polling Terhenti (> 5 Menit)', 'metric_type' => AlertRule::METRIC_POLLING_STALLED, 'threshold_value' => 5, 'duration_minutes' => 5, 'cooldown_minutes' => 15],
        ];

        foreach ($rules as $rule) {
            AlertRule::firstOrCreate(
                ['router_id' => $router->id, 'metric_type' => $rule['metric_type']],
                $rule + ['is_active' => true]
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRouterForm(Router $router, string $tz): array
    {
        return [
            'id' => $router->id,
            'name' => $router->name,
            'host' => $router->host,
            'port' => $router->port,
            'use_ssl' => $router->use_ssl,
            'is_active' => $router->is_active ?? true,
            'has_read_credentials' => $router->exists && $router->hasReadCredentials(),
            'has_write_credentials' => $router->exists && $router->hasWriteCredentials(),
            'wan_interface' => $router->wan_interface,
            'wan_capacity_mbps' => $router->wan_capacity_mbps,
            'monitored_interfaces' => implode(', ', array_filter(
                $router->monitored_interfaces ?? $router->wanInterfaces(),
                fn (string $i) => ! str_contains($i, ',')
            )),
            'isp_ping_targets' => implode(', ', $router->isp_ping_targets ?? ['8.8.8.8']),
            'connection_read_limit' => $router->connection_read_limit,
            'polling_interval_seconds' => $router->polling_interval_seconds,
            'session_timeout_minutes' => $router->session_timeout_minutes,
            'technician_max_block_minutes' => $router->technician_max_block_minutes,
            'raw_retention_days' => $router->raw_retention_days,
            'aggregate_retention_months' => $router->aggregate_retention_months,
            'status' => $router->status ?? 'unknown',
            'routeros_version' => $router->routeros_version,
            'last_polled_at' => $router->last_polled_at?->timezone($tz)->format('H:i:s, d M Y'),
            'last_error' => $router->last_error,
        ];
    }

    /**
     * Detect the server's LAN IP instead of loopback (127.0.0.1 / ::1) for the MikroTik setup script.
     */
    private function detectLanServerIp(Request $request): string
    {
        $serverAddr = (string) $request->server('SERVER_ADDR', '');
        if ($serverAddr !== '' && ! in_array($serverAddr, ['127.0.0.1', '::1'], true) && filter_var($serverAddr, FILTER_VALIDATE_IP)) {
            return $serverAddr;
        }

        $hostIp = @gethostbyname((string) gethostname());
        if ($hostIp && ! in_array($hostIp, ['127.0.0.1', '::1'], true) && filter_var($hostIp, FILTER_VALIDATE_IP)) {
            return $hostIp;
        }

        return '192.168.88.250';
    }
}
