<?php

use App\Models\AlertRule;
use App\Models\Device;
use App\Models\NotificationSetting;
use App\Models\Router;
use App\Models\TrafficMetric;
use App\Models\User;

use function Pest\Laravel\actingAs;

it('manages multiple MikroTik routers and switches between simultaneous all-router view and single-router focus', function () {
    $admin = User::factory()->admin()->create();

    $r1 = Router::create([
        'name' => 'MikroTik Pusat',
        'host' => '172.31.253.236',
        'port' => 8728,
        'wan_interface' => 'ether1-GMEDIA',
        'wan_capacity_mbps' => 100,
        'monitored_interfaces' => ['ether1-GMEDIA'],
        'isp_ping_targets' => ['8.8.8.8'],
        'status' => 'online',
        'cpu_load' => 12,
        'is_active' => true,
    ]);

    // Admin adds a 2nd MikroTik via POST /settings/router.
    actingAs($admin)
        ->post('/settings/router', [
            'name' => 'MikroTik Cabang B',
            'host' => '172.31.254.1',
            'port' => 8728,
            'use_ssl' => false,
            'is_active' => true,
            'wan_interface' => 'ether2-2_LMDC,ether5-5_ASTINETN 10 DEDICATED,ether7-7_INDIHOME_20MB,ether8-STARLINK,ether9-INDIBIZ_150MBPS',
            'wan_capacity_mbps' => 200,
            'monitored_interfaces' => 'ether3-Lokal, ether12',
            'isp_ping_targets' => '1.1.1.1',
            'connection_read_limit' => 500,
            'polling_interval_seconds' => 60,
            'session_timeout_minutes' => 5,
            'technician_max_block_minutes' => 60,
            'raw_retention_days' => 30,
            'aggregate_retention_months' => 12,
        ])
        ->assertRedirect();

    $r2 = Router::where('host', '172.31.254.1')->firstOrFail();
    $r2->update(['status' => 'online', 'cpu_load' => 30]);

    // Default alert rules & notification setting are automatically provisioned for new routers.
    expect(AlertRule::where('router_id', $r2->id)->count())->toBe(7);
    expect(NotificationSetting::where('router_id', $r2->id)->exists())->toBeTrue();

    Device::create(['router_id' => $r1->id, 'ip_address' => '192.168.25.10', 'hostname' => 'PC-PUSAT', 'is_online' => true, 'current_rx_bps' => 10_000_000]);
    Device::create(['router_id' => $r2->id, 'ip_address' => '192.168.50.10', 'hostname' => 'PC-CABANG', 'is_online' => true, 'current_rx_bps' => 25_000_000]);

    TrafficMetric::create(['router_id' => $r1->id, 'interface_name' => 'ether1-GMEDIA', 'rx_bytes_counter' => 1000, 'tx_bytes_counter' => 500, 'rx_bps' => 20_000_000, 'tx_bps' => 5_000_000, 'recorded_at' => now()]);
    TrafficMetric::create(['router_id' => $r2->id, 'interface_name' => 'ether8-STARLINK', 'rx_bytes_counter' => 2000, 'tx_bytes_counter' => 800, 'rx_bps' => 40_000_000, 'tx_bps' => 10_000_000, 'recorded_at' => now()]);

    // 1. Default mode with 2 active routers is 'all' (simultaneous multi-router monitoring).
    $allMetrics = actingAs($admin)->getJson('/api/dashboard/metrics?range=live')->assertOk()->json('data');
    expect($allMetrics['is_multi_mode'])->toBeTrue();
    expect($allMetrics['routers_overview'])->toHaveCount(2);
    expect($allMetrics['routers_overview'][0])->toHaveKeys(['isp_targets_count', 'dns_bypass_24h']);
    expect($allMetrics['devices']['online'])->toBe(2);
    expect($allMetrics['wan']['rx_bps'])->toBe(60_000_000); // 20 Mbps + 40 Mbps combined

    // Devices page in 'all' mode shows both routers' devices.
    $allDevices = actingAs($admin)->get('/devices')->assertOk()->inertiaProps('devices.data');
    expect(collect($allDevices)->pluck('hostname')->all())->toEqualCanonicalizing(['PC-PUSAT', 'PC-CABANG']);

    // 2. Switch focus to router 2 only.
    actingAs($admin)->post('/routers/switch', ['selection' => (string) $r2->id])->assertRedirect();

    $r2Metrics = actingAs($admin)->getJson('/api/dashboard/metrics?range=live')->assertOk()->json('data');
    expect($r2Metrics['is_multi_mode'])->toBeFalse();
    expect($r2Metrics['router']['name'])->toBe('MikroTik Cabang B');
    expect($r2Metrics['devices']['online'])->toBe(1);
    expect($r2Metrics['wan']['rx_bps'])->toBe(40_000_000);

    $r2Devices = actingAs($admin)->get('/devices')->assertOk()->inertiaProps('devices.data');
    expect(collect($r2Devices)->pluck('hostname')->all())->toBe(['PC-CABANG']);

    // 3. Switch back to 'all' and verify reports work in combined mode too.
    actingAs($admin)->post('/routers/switch', ['selection' => 'all'])->assertRedirect();
    $reportProps = actingAs($admin)->get('/reports?period=daily')->assertOk()->inertiaProps('report');
    expect($reportProps['router']['name'])->toContain('Semua MikroTik (2 Router)');

    // 4. Delete router 2 succeeds, but deleting the last remaining router is rejected.
    actingAs($admin)->delete("/settings/router/{$r2->id}")->assertRedirect();
    expect(Router::count())->toBe(1);

    actingAs($admin)->delete("/settings/router/{$r1->id}")->assertSessionHas('error');
    expect(Router::count())->toBe(1);
});
