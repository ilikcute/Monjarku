<?php

use App\Models\AlertEvent;
use App\Models\AuditLog;
use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\DomainActivity;
use App\Models\IspLinkCheck;
use App\Models\NotificationSetting;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Models\TrafficAggregate;
use App\Models\TrafficMetric;
use App\Models\User;
use App\Services\DataRetentionService;
use App\Services\ReportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;

it('aggregates hourly/daily traffic and prunes expired raw metrics & domain activities (FR-11)', function () {
    $router = Router::create([
        'name' => 'MikroTik Utama',
        'host' => '192.168.88.1',
        'port' => 8728,
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 100,
        'raw_retention_days' => 30,
        'aggregate_retention_months' => 12,
        'status' => 'online',
        'is_active' => true,
    ]);

    $device = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.88.33',
        'is_online' => true,
    ]);

    // Recent raw metric (should aggregate and stay)
    TrafficMetric::create([
        'router_id' => $router->id,
        'interface_name' => 'ether1',
        'rx_bytes_counter' => 1000,
        'tx_bytes_counter' => 500,
        'rx_bps' => 40_000_000,
        'tx_bps' => 10_000_000,
        'recorded_at' => now()->subHours(2),
    ]);

    // Expired raw metric & domain activity (> 30 days)
    TrafficMetric::create([
        'router_id' => $router->id,
        'interface_name' => 'ether1',
        'rx_bytes_counter' => 100,
        'tx_bytes_counter' => 50,
        'rx_bps' => 1_000_000,
        'tx_bps' => 500_000,
        'recorded_at' => now()->subDays(35),
    ]);

    DomainActivity::create([
        'router_id' => $router->id,
        'device_id' => $device->id,
        'domain' => 'old-site.com',
        'started_at' => now()->subDays(35),
        'last_seen_at' => now()->subDays(35),
        'status' => 'ended',
    ]);

    $retention = app(DataRetentionService::class);
    $buckets = $retention->aggregate($router);
    $pruned = $retention->prune($router);

    expect($buckets)->toBeGreaterThanOrEqual(2); // hourly + daily
    expect(TrafficAggregate::where('router_id', $router->id)->where('granularity', 'hourly')->exists())->toBeTrue();
    expect(TrafficAggregate::where('router_id', $router->id)->where('granularity', 'daily')->exists())->toBeTrue();
    expect($pruned['traffic_metrics'])->toBe(1);
    expect($pruned['domain_activities'])->toBe(1);
    expect(TrafficMetric::where('router_id', $router->id)->count())->toBe(1);
});

it('exports PDF and Excel reports for Admin and forbids Technician (FR-19, FR-20)', function () {
    $admin = User::factory()->admin()->create();
    $tech = User::factory()->technician()->create();

    Router::create([
        'name' => 'MikroTik Utama',
        'host' => '192.168.88.1',
        'port' => 8728,
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 100,
        'status' => 'online',
        'is_active' => true,
    ]);

    actingAs($tech)->get('/reports/export/pdf')->assertForbidden();
    actingAs($tech)->get('/reports/export/excel')->assertForbidden();

    $pdf = actingAs($admin)->get('/reports/export/pdf?period=daily');
    $pdf->assertOk();
    expect($pdf->headers->get('content-type'))->toContain('application/pdf');

    $excel = actingAs($admin)->get('/reports/export/excel?period=weekly');
    $excel->assertOk();
    expect($excel->headers->get('content-type'))->toContain('spreadsheetml.sheet');
});

it('builds detailed policy analytics, router comparison, top domains, and actionable candidates for decision making', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 16, 11, 0, 0, 'Asia/Jakarta'));

    try {
        $admin = User::factory()->admin()->create();

        $r1 = Router::create([
            'name' => 'MikroTik Cabang A',
            'host' => '192.168.88.1',
            'port' => 8728,
            'wan_interface' => 'ether1',
            'wan_capacity_mbps' => 100,
            'status' => 'online',
            'is_active' => true,
        ]);
        $r2 = Router::create([
            'name' => 'MikroTik Cabang B',
            'host' => '192.168.88.2',
            'port' => 8728,
            'wan_interface' => 'ether1',
            'wan_capacity_mbps' => 150,
            'status' => 'online',
            'is_active' => true,
        ]);

        $catGame = ServiceCategory::create(['slug' => 'game-online', 'name' => 'Game Online', 'color' => '#ef4444', 'domain_patterns' => ['*.tiktok.com'], 'is_active' => true]);
        $catWork = ServiceCategory::create(['slug' => 'lainnya', 'name' => 'Lainnya / Kerja', 'color' => '#10b981', 'domain_patterns' => [], 'is_active' => true]);

        $heavyGamer = Device::create([
            'router_id' => $r1->id,
            'ip_address' => '192.168.88.55',
            'hostname' => 'PC-GAMER',
            'is_online' => true,
            'access_profile' => Device::PROFILE_NORMAL,
        ]);

        $workTime = now()->timezone('Asia/Jakarta')->setTime(10, 30)->utc();

        TrafficMetric::create([
            'router_id' => $r1->id,
            'interface_name' => 'ether1',
            'rx_bytes_counter' => 50_000_000,
            'tx_bytes_counter' => 10_000_000,
            'rx_bps' => 85_000_000,
            'tx_bps' => 15_000_000,
            'recorded_at' => $workTime,
        ]);

        DeviceTrafficSample::create([
            'router_id' => $r1->id,
            'device_id' => $heavyGamer->id,
            'rx_bytes_delta' => 300_000_000,
            'tx_bytes_delta' => 20_000_000,
            'rx_bps' => 20_000_000,
            'tx_bps' => 2_000_000,
            'recorded_at' => $workTime,
        ]);

        CategoryTrafficSample::create([
            'router_id' => $r1->id,
            'service_category_id' => $catGame->id,
            'rx_bytes_delta' => 250_000_000,
            'tx_bytes_delta' => 10_000_000,
            'recorded_at' => $workTime,
        ]);
        CategoryTrafficSample::create([
            'router_id' => $r1->id,
            'service_category_id' => $catWork->id,
            'rx_bytes_delta' => 60_000_000,
            'tx_bytes_delta' => 10_000_000,
            'recorded_at' => $workTime,
        ]);

        DomainActivity::create([
            'router_id' => $r1->id,
            'device_id' => $heavyGamer->id,
            'service_category_id' => $catGame->id,
            'domain' => 'play.mobilelegends.com',
            'rx_bytes' => 250_000_000,
            'tx_bytes' => 10_000_000,
            'started_at' => $workTime->copy()->subMinutes(15),
            'last_seen_at' => $workTime,
            'status' => 'active',
        ]);

        DnsBypassEvent::create([
            'router_id' => $r1->id,
            'device_id' => $heavyGamer->id,
            'source_ip' => '192.168.88.55',
            'bypass_type' => DnsBypassEvent::TYPE_DOT,
            'target_info' => '8.8.8.8:853',
            'hit_count' => 12,
            'first_detected_at' => $workTime->copy()->subMinutes(10),
            'last_detected_at' => $workTime,
        ]);

        IspLinkCheck::create([
            'router_id' => $r1->id,
            'target' => '8.8.8.8',
            'status' => 'up',
            'latency_ms' => 18.5,
            'packet_loss_percent' => 0,
            'checked_at' => $workTime,
        ]);

        $report = actingAs($admin)->get('/reports?period=daily')->assertOk()->inertiaProps('report');

        expect($report['summary']['non_work_percent'])->toBeGreaterThan(70.0);
        expect($report['summary']['dns_bypass_count'])->toBe(12);
        expect($report['work_hours_analysis']['work_hours_non_work_percent'])->toBeGreaterThan(70.0);
        expect($report['router_comparison'])->toHaveCount(2);
        expect($report['policy_recommendations'])->not->toBeEmpty();

        expect($report['top_domains'][0]['domain'])->toBe('play.mobilelegends.com');
        expect($report['top_domains'][0]['policy_hint'])->toBe('Kandidat Blokir (Pola A/B)');

        expect($report['policy_candidates'])->toHaveCount(1);
        expect($report['policy_candidates'][0]['ip_address'])->toBe('192.168.88.55');
        expect($report['policy_candidates'][0]['recommendation_code'])->toBe(Device::PROFILE_ONLY_CHAT_GOOGLE);
        expect($report['policy_candidates'][0]['dns_bypass_hits'])->toBe(12);

        // Ensure full enriched report exports cleanly to PDF and Excel.
        actingAs($admin)->get('/reports/export/pdf?period=daily')->assertOk();
        actingAs($admin)->get('/reports/export/excel?period=daily')->assertOk();
    } finally {
        Carbon::setTestNow();
    }
});

it('filters audit logs by WIB timezone boundaries, prunes old bypass/alert records, and switches ISP chart targets', function () {
    $admin = User::factory()->admin()->create();

    $r1 = Router::create([
        'name' => 'MikroTik 236',
        'host' => '172.31.253.236',
        'port' => 8728,
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 100,
        'isp_ping_targets' => ['8.8.8.8', '1.1.1.1'],
        'raw_retention_days' => 30,
        'aggregate_retention_months' => 12,
        'status' => 'online',
        'is_active' => true,
    ]);

    // 01:30 WIB on 2026-12-16 is 18:30 UTC on 2026-12-15 -> must appear when filtering WIB date 2026-12-16!
    AuditLog::create([
        'actor_name' => 'Admin Pagi',
        'actor_role' => 'admin',
        'action' => 'block_device',
        'target_type' => 'device',
        'target_label' => 'PC-TEST',
        'result' => 'success',
        'created_at' => Carbon::create(2026, 12, 16, 1, 30, 0, 'Asia/Jakarta')->utc(),
    ]);

    $logs = actingAs($admin)
        ->get('/audit-logs?from=2026-12-16&to=2026-12-16')
        ->assertOk()
        ->inertiaProps('logs.data');
    expect($logs)->toHaveCount(1);
    expect($logs[0]['actor_name'])->toBe('Admin Pagi');

    // Prune also cleans expired dns_bypass_events and alert_events.
    DnsBypassEvent::create([
        'router_id' => $r1->id,
        'source_ip' => '192.168.25.55',
        'bypass_type' => DnsBypassEvent::TYPE_DOH,
        'target_info' => '1.1.1.1:443',
        'hit_count' => 3,
        'first_detected_at' => now()->subDays(45),
        'last_detected_at' => now()->subDays(45),
    ]);
    AlertEvent::create([
        'router_id' => $r1->id,
        'event_type' => 'triggered',
        'severity' => 'warning',
        'title' => 'Old Alert',
        'message' => 'Expired alert',
        'current_value' => '90%',
        'telegram_status' => 'sent',
        'created_at' => now()->subMonths(15),
    ]);

    $pruned = app(DataRetentionService::class)->prune($r1);
    expect($pruned['dns_bypass_events'])->toBe(1);
    expect($pruned['alert_events'])->toBe(1);

    // ISP page switches chart cleanly when chart_router_id & chart_target are selected.
    IspLinkCheck::create([
        'router_id' => $r1->id,
        'target' => '1.1.1.1',
        'status' => 'up',
        'latency_ms' => 11.5,
        'packet_loss_percent' => 0,
        'checked_at' => now(),
    ]);

    $ispProps = actingAs($admin)
        ->get("/isp?chart_router_id={$r1->id}&chart_target=1.1.1.1")
        ->assertOk()
        ->inertiaProps();
    expect($ispProps['selectedChartTarget'])->toBe('1.1.1.1');
    expect($ispProps['chart']['latency'])->toBe([11.5]);

    // Unchecked target (8.8.8.8) reports null uptime instead of a misleading 0%.
    $targetsByIp = collect($ispProps['targets'])->keyBy('target');
    expect($targetsByIp->get('8.8.8.8')['uptime_24h_percent'])->toBeNull();
    expect($targetsByIp->get('1.1.1.1')['uptime_24h_percent'])->toBe(100);
});

it('handles malformed filter dates safely, respects router work-hours schedule, and sends deduplicated scheduled Telegram reports', function () {
    $admin = User::factory()->admin()->create();

    $router = Router::create([
        'name' => 'MikroTik 236',
        'host' => '172.31.253.236',
        'port' => 8728,
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 100,
        'work_hours_start' => '09:00',
        'work_hours_end' => '16:00',
        'work_hours_days' => [1, 2, 3, 4, 5],
        'status' => 'online',
        'is_active' => true,
    ]);

    $catSosmed = ServiceCategory::create([
        'slug' => 'sosmed',
        'name' => 'Media Sosial',
        'color' => '#f59e0b',
        'domain_patterns' => ['*.tiktok.com'],
        'is_active' => true,
    ]);

    // Saturday 10:00 WIB (outside Mon-Fri schedule) vs Monday 10:00 WIB (inside 09:00-16:00 Mon-Fri).
    $sat10 = Carbon::create(2026, 12, 12, 10, 0, 0, 'Asia/Jakarta')->utc();
    $mon10 = Carbon::create(2026, 12, 14, 10, 0, 0, 'Asia/Jakarta')->utc();

    CategoryTrafficSample::create([
        'router_id' => $router->id,
        'service_category_id' => $catSosmed->id,
        'rx_bytes_delta' => 50_000_000,
        'tx_bytes_delta' => 0,
        'recorded_at' => $sat10,
    ]);
    CategoryTrafficSample::create([
        'router_id' => $router->id,
        'service_category_id' => $catSosmed->id,
        'rx_bytes_delta' => 20_000_000,
        'tx_bytes_delta' => 0,
        'recorded_at' => $mon10,
    ]);

    $report = app(ReportService::class)->build($router, 'custom', '2026-12-12', '2026-12-15');
    expect($report['work_hours_analysis']['work_hours_label'])->toBe('09:00 – 16:00 WIB');
    expect($report['work_hours_analysis']['work_hours_non_work_bytes'])->toBe(20_000_000);
    expect($report['work_hours_analysis']['off_hours_non_work_bytes'])->toBe(50_000_000);

    // Malformed query dates must not throw HTTP 500 on /reports or /audit-logs.
    actingAs($admin)->get('/reports?period=custom&from=not-a-date&to=9999-99-99')->assertOk();
    actingAs($admin)->get('/audit-logs?from=2026-99-99&to=2026-02-31')->assertOk();

    // Scheduled Telegram report command sends daily + weekly on Monday 08:00 WIB and deduplicates repeated runs.
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200),
    ]);
    NotificationSetting::create([
        'router_id' => $router->id,
        'telegram_bot_token' => '123456:TEST-TOKEN',
        'telegram_chat_id' => '-100111222',
        'telegram_enabled' => true,
        'daily_report_enabled' => true,
        'daily_report_time' => '08:00',
        'weekly_report_enabled' => true,
        'weekly_report_day' => 1,
    ]);

    Carbon::setTestNow(Carbon::create(2026, 12, 14, 8, 5, 0, 'Asia/Jakarta'));
    try {
        Artisan::call('netwatch:send-scheduled-report');
        Http::assertSentCount(2);

        // Running again within the same day/week must send 0 duplicates.
        Artisan::call('netwatch:send-scheduled-report');
        Http::assertSentCount(2);
    } finally {
        Carbon::setTestNow();
    }
});
