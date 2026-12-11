<?php

use App\Http\Controllers\DashboardController;
use App\Models\Router;
use App\Models\TrafficMetric;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\seed;

it('renders every NetWatch page cleanly for Admin and enforces Technician restrictions', function () {
    seed(DatabaseSeeder::class);

    $admin = User::where('role', User::ROLE_ADMIN)->firstOrFail();
    $tech = User::where('role', User::ROLE_TEKNISI)->firstOrFail();

    $sharedPages = ['/', '/devices', '/bandwidth', '/activities', '/isp', '/alerts', '/reports', '/audit-logs'];
    $adminOnlyPages = ['/settings/router', '/users'];

    foreach (array_merge($sharedPages, $adminOnlyPages) as $uri) {
        actingAs($admin)->get($uri)->assertOk();
    }

    actingAs($admin)
        ->getJson('/api/dashboard/metrics?range=live')
        ->assertOk()
        ->assertJsonStructure(['data' => ['router', 'health', 'wan', 'isp', 'devices', 'chart', 'top_users', 'recent_alerts']]);

    foreach ($sharedPages as $uri) {
        actingAs($tech)->get($uri)->assertOk();
    }

    foreach ($adminOnlyPages as $uri) {
        actingAs($tech)->get($uri)->assertForbidden();
    }
});

it('returns per-category IP/device breakdown with accessed domains on /bandwidth (FR-08)', function () {
    seed(DatabaseSeeder::class);
    $admin = User::where('role', User::ROLE_ADMIN)->firstOrFail();

    $response = actingAs($admin)->get('/bandwidth?range=24h');
    $response->assertOk();

    $props = $response->inertiaProps();
    $categories = collect($props['categoryUsage']);
    expect($categories)->not->toBeEmpty();

    $game = $categories->firstWhere('name', 'Game Online');
    expect($game)->not->toBeNull();
    expect($game['device_count'])->toBeGreaterThan(0);
    expect($game['devices'][0])->toHaveKeys(['device_id', 'ip_address', 'name', 'total_formatted', 'domains', 'last_seen_at']);
});

it('returns simultaneous per-router realtime charts and aggregated multi-WAN series on dashboard', function () {
    seed(DatabaseSeeder::class);
    $admin = User::where('role', User::ROLE_ADMIN)->firstOrFail();

    $router2 = Router::create([
        'name' => 'MikroTik Cabang 2',
        'host' => '192.168.88.2',
        'port' => 8728,
        'wan_interface' => 'ether1-ISP1,ether2-ISP2',
        'wan_capacity_mbps' => 150,
        'monitored_interfaces' => ['ether1-ISP1', 'ether2-ISP2', 'ether3-LAN'],
        'isp_ping_targets' => ['8.8.4.4', '1.0.0.1'],
        'is_active' => true,
        'status' => 'online',
    ]);

    $now = now()->startOfMinute();
    TrafficMetric::create([
        'router_id' => $router2->id,
        'interface_name' => 'ether1-ISP1',
        'rx_bytes' => 1000,
        'tx_bytes' => 500,
        'rx_bps' => 10_000_000,
        'tx_bps' => 3_000_000,
        'recorded_at' => $now,
    ]);
    TrafficMetric::create([
        'router_id' => $router2->id,
        'interface_name' => 'ether2-ISP2',
        'rx_bytes' => 2000,
        'tx_bytes' => 800,
        'rx_bps' => 25_000_000,
        'tx_bps' => 7_000_000,
        'recorded_at' => $now,
    ]);

    $response = actingAs($admin)
        ->getJson('/api/dashboard/metrics?range=live&router_id=all')
        ->assertOk();

    $payload = $response->json('data');
    expect($payload['is_multi_mode'])->toBeTrue();
    expect(count($payload['routers_overview']))->toBeGreaterThanOrEqual(2);

    $r2 = collect($payload['routers_overview'])->firstWhere('id', $router2->id);
    expect($r2)->not->toBeNull();
    expect($r2['active_interface'])->toBe(DashboardController::ALL_WAN_INTERFACE);
    expect($r2['chart']['rx_bps'])->toBe([35_000_000]);
    expect($r2['chart']['tx_bps'])->toBe([10_000_000]);
    expect($r2['chart']['unit'])->toBe('Mbps');

    // Per-router interface override should switch only that router chart cleanly.
    $override = actingAs($admin)
        ->getJson("/api/dashboard/metrics?range=live&router_id=all&router_interfaces[{$router2->id}]=ether1-ISP1")
        ->assertOk();
    $r2Override = collect($override->json('data.routers_overview'))->firstWhere('id', $router2->id);
    expect($r2Override['active_interface'])->toBe('ether1-ISP1');
    expect($r2Override['chart']['rx_bps'])->toBe([10_000_000]);
});
