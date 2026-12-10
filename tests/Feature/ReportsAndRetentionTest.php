<?php

use App\Models\Device;
use App\Models\DomainActivity;
use App\Models\Router;
use App\Models\TrafficAggregate;
use App\Models\TrafficMetric;
use App\Models\User;
use App\Services\DataRetentionService;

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
