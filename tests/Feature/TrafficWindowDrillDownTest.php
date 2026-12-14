<?php

use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DomainActivity;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Models\TrafficAggregate;
use App\Models\User;
use Illuminate\Support\Carbon;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

it('includes aligned bucket timestamps in dashboard chart series and isolates traffic-window drill-down by time and router', function () {
    $user = User::factory()->create();

    $routerA = Router::create([
        'name' => 'MikroTik 237',
        'host' => '172.31.253.237',
        'port' => 8728,
        'wan_interface' => 'ether9_INDIBIZ100MB,ether2-2_INDIBIZ_LMDC',
        'wan_capacity_mbps' => 150,
        'monitored_interfaces' => ['ether9_INDIBIZ100MB', 'ether2-2_INDIBIZ_LMDC'],
        'isp_ping_targets' => ['8.8.4.4'],
        'is_active' => true,
        'status' => 'online',
    ]);

    $routerB = Router::create([
        'name' => 'MikroTik 236',
        'host' => '172.31.253.236',
        'port' => 8728,
        'wan_interface' => 'ether4-INDIBIZ_150MBPS',
        'wan_capacity_mbps' => 150,
        'monitored_interfaces' => ['ether4-INDIBIZ_150MBPS'],
        'isp_ping_targets' => ['8.8.4.4'],
        'is_active' => true,
        'status' => 'online',
    ]);

    $catStream = ServiceCategory::create([
        'slug' => 'streaming-video',
        'name' => 'Streaming Video',
        'color' => '#ef4444',
        'domain_patterns' => ['youtube.com'],
        'is_system' => true,
        'is_active' => true,
    ]);

    $spikeHourLocal = Carbon::now('Asia/Jakarta')->subHours(3)->startOfHour();
    $spikeHourUtc = $spikeHourLocal->copy()->utc();
    $outsideUtc = $spikeHourUtc->copy()->subHours(4);

    TrafficAggregate::create([
        'router_id' => $routerA->id,
        'interface_name' => 'ether9_INDIBIZ100MB',
        'granularity' => 'hourly',
        'bucket_start' => $spikeHourUtc,
        'avg_rx_bps' => 18_000_000,
        'max_rx_bps' => 25_000_000,
        'avg_tx_bps' => 1_500_000,
        'max_tx_bps' => 2_000_000,
        'total_rx_bytes' => 10_000_000,
        'total_tx_bytes' => 1_000_000,
        'sample_count' => 60,
    ]);

    $devSpike = Device::create([
        'router_id' => $routerA->id,
        'ip_address' => '192.168.48.215',
        'hostname' => 'DC-ADM-CHIF',
        'is_online' => true,
    ]);
    $devOutside = Device::create([
        'router_id' => $routerA->id,
        'ip_address' => '192.168.48.99',
        'hostname' => 'PC-PAGI',
        'is_online' => true,
    ]);
    $devRouterB = Device::create([
        'router_id' => $routerB->id,
        'ip_address' => '192.168.25.50',
        'hostname' => 'SERVER-236',
        'is_online' => true,
    ]);

    DeviceTrafficSample::create([
        'router_id' => $routerA->id,
        'device_id' => $devSpike->id,
        'rx_bytes_delta' => 500_000_000,
        'tx_bytes_delta' => 20_000_000,
        'rx_bps' => 18_000_000,
        'tx_bps' => 1_000_000,
        'recorded_at' => $spikeHourUtc->copy()->addMinutes(20),
    ]);
    DeviceTrafficSample::create([
        'router_id' => $routerA->id,
        'device_id' => $devOutside->id,
        'rx_bytes_delta' => 900_000_000,
        'tx_bytes_delta' => 10_000_000,
        'rx_bps' => 30_000_000,
        'tx_bps' => 1_000_000,
        'recorded_at' => $outsideUtc,
    ]);
    DeviceTrafficSample::create([
        'router_id' => $routerB->id,
        'device_id' => $devRouterB->id,
        'rx_bytes_delta' => 800_000_000,
        'tx_bytes_delta' => 50_000_000,
        'rx_bps' => 25_000_000,
        'tx_bps' => 2_000_000,
        'recorded_at' => $spikeHourUtc->copy()->addMinutes(15),
    ]);

    CategoryTrafficSample::create([
        'router_id' => $routerA->id,
        'service_category_id' => $catStream->id,
        'device_id' => $devSpike->id,
        'rx_bytes_delta' => 450_000_000,
        'tx_bytes_delta' => 10_000_000,
        'recorded_at' => $spikeHourUtc->copy()->addMinutes(25),
    ]);

    DomainActivity::create([
        'router_id' => $routerA->id,
        'device_id' => $devSpike->id,
        'service_category_id' => $catStream->id,
        'domain' => 'googlevideo.com',
        'rx_bytes' => 400_000_000,
        'tx_bytes' => 5_000_000,
        'rx_bps' => 15_000_000,
        'tx_bps' => 500_000,
        'started_at' => $spikeHourUtc->copy()->addMinutes(10),
        'last_seen_at' => $spikeHourUtc->copy()->addMinutes(35),
        'status' => 'ended',
    ]);

    DomainActivity::create([
        'router_id' => $routerA->id,
        'device_id' => $devOutside->id,
        'service_category_id' => $catStream->id,
        'domain' => 'old-domain.example',
        'rx_bytes' => 700_000_000,
        'tx_bytes' => 5_000_000,
        'rx_bps' => 20_000_000,
        'tx_bps' => 500_000,
        'started_at' => $outsideUtc,
        'last_seen_at' => $outsideUtc->copy()->addMinutes(10),
        'status' => 'ended',
    ]);

    getJson('/api/dashboard/traffic-window?start=2026-12-13T19:00:00%2B07:00&end=2026-12-13T19:59:59%2B07:00')
        ->assertUnauthorized();

    $metrics = actingAs($user)
        ->getJson("/api/dashboard/metrics?range=24h&router_id={$routerA->id}")
        ->assertOk()
        ->json('data');

    expect($metrics['chart']['buckets'])->toHaveCount(count($metrics['chart']['labels']));
    $bucket = $metrics['chart']['buckets'][0];
    expect($bucket)->toHaveKeys(['start', 'end', 'label', 'range_label']);

    $windowRes = actingAs($user)
        ->getJson('/api/dashboard/traffic-window?'.http_build_query([
            'router_id' => $routerA->id,
            'start' => $bucket['start'],
            'end' => $bucket['end'],
        ]))
        ->assertOk()
        ->json('data');

    expect($windowRes['router']['id'])->toBe($routerA->id);
    expect(collect($windowRes['top_users'])->pluck('ip_address')->all())->toBe(['192.168.48.215']);
    expect(collect($windowRes['top_domains'])->pluck('domain')->all())->toBe(['googlevideo.com']);
    expect($windowRes['categories'][0]['name'])->toBe('Streaming Video');
});

it('filters /bandwidth page by custom start/end window and router_id', function () {
    $user = User::factory()->create();

    $router = Router::create([
        'name' => 'MikroTik 237',
        'host' => '172.31.253.237',
        'port' => 8728,
        'wan_interface' => 'ether9_INDIBIZ100MB',
        'wan_capacity_mbps' => 150,
        'monitored_interfaces' => ['ether9_INDIBIZ100MB'],
        'isp_ping_targets' => ['8.8.4.4'],
        'is_active' => true,
        'status' => 'online',
    ]);

    $devIn = Device::create(['router_id' => $router->id, 'ip_address' => '192.168.48.215', 'hostname' => 'DC-ADM-CHIF']);
    $devOut = Device::create(['router_id' => $router->id, 'ip_address' => '192.168.48.50', 'hostname' => 'OUTSIDE-PC']);

    $startLocal = Carbon::now('Asia/Jakarta')->subHours(2)->startOfHour();
    $endLocal = $startLocal->copy()->addHour()->subSecond();

    DeviceTrafficSample::create([
        'router_id' => $router->id,
        'device_id' => $devIn->id,
        'rx_bytes_delta' => 250_000_000,
        'tx_bytes_delta' => 5_000_000,
        'rx_bps' => 12_000_000,
        'tx_bps' => 500_000,
        'recorded_at' => $startLocal->copy()->utc()->addMinutes(10),
    ]);

    DeviceTrafficSample::create([
        'router_id' => $router->id,
        'device_id' => $devOut->id,
        'rx_bytes_delta' => 999_000_000,
        'tx_bytes_delta' => 5_000_000,
        'rx_bps' => 45_000_000,
        'tx_bps' => 500_000,
        'recorded_at' => $startLocal->copy()->utc()->subHours(5),
    ]);

    $props = actingAs($user)
        ->get('/bandwidth?'.http_build_query([
            'router_id' => $router->id,
            'start' => $startLocal->toIso8601String(),
            'end' => $endLocal->toIso8601String(),
        ]))
        ->assertOk()
        ->inertiaProps();

    expect($props['range'])->toBe('custom');
    expect($props['customWindow'])->not->toBeNull();
    expect($props['activeRouterId'])->toBe($router->id);
    expect(collect($props['topUsers'])->pluck('ip_address')->all())->toBe(['192.168.48.215']);
});

