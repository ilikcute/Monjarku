<?php

use App\Contracts\MikroTikClient;
use App\Models\AlertRule;
use App\Models\AuditLog;
use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\DomainActivity;
use App\Models\IspLinkCheck;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Models\TrafficMetric;
use App\Models\User;
use App\Services\MikroTik\RouterOsV6Client;
use App\Services\PollingService;
use App\Services\RouterControlService;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

function makeRouter(array $overrides = []): Router
{
    return Router::create(array_merge([
        'name' => 'Test MikroTik',
        'host' => '192.168.88.1',
        'port' => 8728,
        'use_ssl' => false,
        'read_username' => 'nw_read',
        'read_password' => 'secret-read',
        'write_username' => 'nw_write',
        'write_password' => 'secret-write',
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 100,
        'monitored_interfaces' => ['ether1'],
        'isp_ping_targets' => ['8.8.8.8'],
        'connection_read_limit' => 500,
        'polling_interval_seconds' => 60,
        'session_timeout_minutes' => 5,
        'technician_max_block_minutes' => 60,
        'raw_retention_days' => 30,
        'aggregate_retention_months' => 12,
        'status' => 'unknown',
        'is_active' => true,
    ], $overrides));
}

it('polls metrics, handles counter reboot reset, detects domain sessions, CDN, DNS bypass, and ISP consecutive failures', function () {
    Queue::fake();

    ServiceCategory::create([
        'slug' => 'sosmed',
        'name' => 'Sosmed',
        'color' => '#f59e0b',
        'domain_patterns' => ['*.tiktok.com', '*.tiktokcdn.com'],
        'is_active' => true,
    ]);
    ServiceCategory::create([
        'slug' => 'download-besar',
        'name' => 'Download Besar',
        'color' => '#8b5cf6',
        'domain_patterns' => [],
        'is_active' => true,
    ]);
    ServiceCategory::create([
        'slug' => 'lainnya',
        'name' => 'Lainnya',
        'color' => '#10b981',
        'domain_patterns' => [],
        'is_active' => true,
    ]);

    $router = makeRouter();

    // Seed previous high counter so next poll simulates router reboot counter wrap (FR-03).
    TrafficMetric::create([
        'router_id' => $router->id,
        'interface_name' => 'ether1',
        'rx_bytes_counter' => 999_000_000,
        'tx_bytes_counter' => 500_000_000,
        'rx_bps' => 10_000_000,
        'tx_bps' => 2_000_000,
        'recorded_at' => now()->subMinute(),
    ]);

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('fetchResource')->andReturn([
        'cpu_load' => 22,
        'memory_used_mb' => 120,
        'memory_total_mb' => 512,
        'uptime' => '10m',
        'version' => '6.49.15',
    ]);
    $mock->shouldReceive('fetchInterfaces')->andReturn([
        ['name' => 'ether1', 'rx_bytes' => 50_000, 'tx_bytes' => 10_000, 'running' => true],
    ]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([
        ['ip' => '192.168.88.20', 'mac' => 'AA:BB:CC:DD:EE:01', 'hostname' => 'LAPTOP-USER1', 'active' => true],
    ]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([]);
    $mock->shouldReceive('fetchSimpleQueues')->andReturn([]);
    $mock->shouldReceive('fetchActiveConnections')->andReturn([
        [
            'src_ip' => '192.168.88.20',
            'dst_ip' => '104.18.10.2',
            'dst_port' => 443,
            'protocol' => 'tcp',
            'rx_bytes' => 12_000_000,
            'tx_bytes' => 500_000,
            'tls_host' => null,
        ],
    ]);
    $mock->shouldReceive('fetchDnsCache')->andReturn([
        '104.18.10.2' => 'v16.tiktokcdn.com',
    ]);
    $mock->shouldReceive('fetchFirewallCounters')->andReturn([
        [
            'comment' => 'netwatch-bypass-doh',
            'bytes' => 4096,
            'packets' => 10,
            'src_ip' => '192.168.88.20',
            'dst_address' => '1.1.1.1:443',
        ],
    ]);
    // 1st failed ping must NOT immediately declare ISP down (requires 3 consecutive failures per FR-18).
    $mock->shouldReceive('pingHost')->andReturn([
        'reachable' => false,
        'latency_ms' => null,
        'packet_loss_percent' => 100,
    ]);

    app()->instance(MikroTikClient::class, $mock);

    $result = app(PollingService::class)->pollRouter($router);
    expect($result['ok'])->toBeTrue();

    // Reboot counter drop produces 0 bps instead of bogus negative/huge spike.
    $latestMetric = TrafficMetric::where('router_id', $router->id)->latest('id')->first();
    expect($latestMetric->rx_bps)->toBe(0);

    // Domain activity created, matched to Sosmed, flagged as CDN estimate.
    $activity = DomainActivity::where('router_id', $router->id)->first();
    expect($activity)->not->toBeNull();
    expect($activity->domain)->toBe('v16.tiktokcdn.com');
    expect($activity->is_cdn_estimate)->toBeTrue();
    expect($activity->status)->toBe('active');

    // DNS bypass detected, flagged on device, and recorded in AuditLog (FR-10).
    expect(DnsBypassEvent::where('source_ip', '192.168.88.20')->where('bypass_type', 'doh')->exists())->toBeTrue();
    expect(Device::where('ip_address', '192.168.88.20')->first()->dns_bypass_suspected)->toBeTrue();
    expect(AuditLog::where('action', 'detect_dns_bypass')->exists())->toBeTrue();

    // First single ping failure stays 'up' with consecutive_failures = 1.
    $firstCheck = IspLinkCheck::where('router_id', $router->id)->latest('id')->first();
    expect($firstCheck->status)->toBe('up');
    expect($firstCheck->consecutive_failures)->toBe(1);

    // Poll twice more -> 3rd consecutive failure transitions ISP link to 'down' (FR-18).
    app(PollingService::class)->pollRouter($router->fresh());
    app(PollingService::class)->pollRouter($router->fresh());
    $thirdCheck = IspLinkCheck::where('router_id', $router->id)->latest('id')->first();
    expect($thirdCheck->status)->toBe('down');
    expect($thirdCheck->consecutive_failures)->toBe(3);

    // Simulate domain session aging past timeout (5 minutes) -> session ends (FR-09).
    $activity->update(['last_seen_at' => now()->subMinutes(10)]);
    $mockNoConn = Mockery::mock(MikroTikClient::class);
    $mockNoConn->shouldReceive('fetchResource')->andReturn(['cpu_load' => 15, 'memory_used_mb' => 100, 'memory_total_mb' => 512, 'uptime' => '20m', 'version' => '6.49.15']);
    $mockNoConn->shouldReceive('fetchInterfaces')->andReturn([]);
    $mockNoConn->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $mockNoConn->shouldReceive('fetchArpEntries')->andReturn([]);
    $mockNoConn->shouldReceive('fetchSimpleQueues')->andReturn([]);
    $mockNoConn->shouldReceive('fetchActiveConnections')->andReturn([]);
    $mockNoConn->shouldReceive('fetchDnsCache')->andReturn([]);
    $mockNoConn->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mockNoConn->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 12.5, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $mockNoConn);

    app(PollingService::class)->pollRouter($router->fresh());
    expect($activity->fresh()->status)->toBe('ended');
});

it('marks router offline gracefully and triggers alert when router is unreachable', function () {
    Queue::fake();

    $router = makeRouter(['status' => 'online']);
    AlertRule::create([
        'router_id' => $router->id,
        'name' => 'Router Offline',
        'metric_type' => AlertRule::METRIC_ROUTER_OFFLINE,
        'threshold_value' => 1,
        'duration_minutes' => 1,
        'cooldown_minutes' => 15,
        'is_active' => true,
    ]);

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('fetchResource')->andThrow(new RuntimeException('Connection refused'));
    app()->instance(MikroTikClient::class, $mock);

    $result = app(PollingService::class)->pollRouter($router);

    expect($result['ok'])->toBeFalse();
    expect($router->fresh()->status)->toBe('offline');
    expect($router->fresh()->alertEvents()->where('event_type', 'triggered')->count())->toBe(1);
});

it('detects DNS bypass directly from active connections and marks unresolved traffic as unmonitored in the same cycle', function () {
    Queue::fake();

    $router = makeRouter();

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 10, 'memory_used_mb' => 90, 'memory_total_mb' => 512, 'uptime' => '1d', 'version' => '6.49.15']);
    $mock->shouldReceive('fetchInterfaces')->andReturn([]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([
        ['ip' => '192.168.88.77', 'mac' => 'AA:BB:CC:11:22:33', 'hostname' => 'HP-BYPASS', 'active' => true],
    ]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([]);
    $mock->shouldReceive('fetchSimpleQueues')->andReturn([]);
    $mock->shouldReceive('fetchActiveConnections')->andReturn([
        // DoT connection (port 853) + unknown HTTPS destination not in router DNS cache
        ['src_ip' => '192.168.88.77', 'dst_ip' => '1.1.1.1', 'dst_port' => 853, 'protocol' => 'tcp', 'rx_bytes' => 5_000, 'tx_bytes' => 2_000, 'tls_host' => null],
        ['src_ip' => '192.168.88.77', 'dst_ip' => '203.0.113.55', 'dst_port' => 443, 'protocol' => 'tcp', 'rx_bytes' => 4_000_000, 'tx_bytes' => 200_000, 'tls_host' => null],
    ]);
    $mock->shouldReceive('fetchDnsCache')->andReturn([]);
    $mock->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 14.0, 'packet_loss_percent' => 0]);

    app()->instance(MikroTikClient::class, $mock);

    app(PollingService::class)->pollRouter($router);

    expect(DnsBypassEvent::where('source_ip', '192.168.88.77')->where('bypass_type', 'dot')->exists())->toBeTrue();
    $unmonitored = DomainActivity::where('domain', '(domain tidak terpantau)')->first();
    expect($unmonitored)->not->toBeNull();
    expect($unmonitored->is_dns_unmonitored)->toBeTrue();
});

it('still syncs DHCP/ARP devices and multi-WAN interfaces when secondary collectors fail', function () {
    Queue::fake();

    $router = makeRouter([
        'wan_interface' => 'ether1-GMEDIA,ether7-STARLINK',
        'monitored_interfaces' => ['ether1-GMEDIA', 'ether7-STARLINK'],
    ]);

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 15, 'memory_used_mb' => 100, 'memory_total_mb' => 512, 'uptime' => '2d', 'version' => '6.49.15']);
    $mock->shouldReceive('fetchInterfaces')->andReturn([
        ['name' => 'ether1-GMEDIA', 'rx_bytes' => 10_000, 'tx_bytes' => 5_000, 'running' => true],
        ['name' => 'ether7-STARLINK', 'rx_bytes' => 20_000, 'tx_bytes' => 8_000, 'running' => true],
    ]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([
        ['ip' => '172.31.253.10', 'mac' => 'AA:BB:CC:DD:EE:10', 'hostname' => 'PC-KANTOR', 'active' => true],
    ]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([
        ['ip' => '172.31.253.11', 'mac' => 'AA:BB:CC:DD:EE:11', 'complete' => true],
    ]);
    // Simulate limited policy / unsupported menu on secondary collectors.
    $mock->shouldReceive('fetchSimpleQueues')->andThrow(new RuntimeException('not enough permissions'));
    $mock->shouldReceive('fetchActiveConnections')->andThrow(new RuntimeException('not enough permissions'));
    $mock->shouldReceive('fetchDnsCache')->andThrow(new RuntimeException('not enough permissions'));
    $mock->shouldReceive('fetchFirewallCounters')->andThrow(new RuntimeException('not enough permissions'));
    $mock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 10.0, 'packet_loss_percent' => 0]);

    app()->instance(MikroTikClient::class, $mock);

    $result = app(PollingService::class)->pollRouter($router);

    expect($result['ok'])->toBeTrue();
    expect($router->wanInterfaces())->toBe(['ether1-GMEDIA', 'ether7-STARLINK']);
    expect(Device::where('router_id', $router->id)->count())->toBe(2);
    expect(TrafficMetric::where('router_id', $router->id)->pluck('interface_name')->all())
        ->toEqualCanonicalizing(['ether1-GMEDIA', 'ether7-STARLINK']);
});

it('discovers routed LAN devices from Simple Queues and active connections when DHCP/ARP are empty', function () {
    Queue::fake();

    $router = makeRouter();

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 5, 'memory_used_mb' => 80, 'memory_total_mb' => 1024, 'uptime' => '10d', 'version' => '6.49.17']);
    $mock->shouldReceive('fetchInterfaces')->andReturn([]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([]);
    $mock->shouldReceive('fetchSimpleQueues')->andReturn([
        ['name' => 'IC Aris', 'target_ip' => '192.168.25.36', 'rx_bytes' => 5_000_000, 'tx_bytes' => 1_000_000, 'max_limit_up' => '1M', 'max_limit_down' => '1M'],
    ]);
    $mock->shouldReceive('fetchActiveConnections')->andReturn([
        ['src_ip' => '192.168.25.201', 'dst_ip' => '57.144.151.32', 'dst_port' => 443, 'protocol' => 'udp', 'rx_bytes' => 12_000_000, 'tx_bytes' => 2_000_000, 'tls_host' => null],
        // Non-host/broadcast/public IPs and router's own upstream DNS must be ignored.
        ['src_ip' => '0.0.0.0', 'dst_ip' => '1.1.1.1', 'dst_port' => 443, 'protocol' => 'tcp', 'rx_bytes' => 9_000_000, 'tx_bytes' => 9_000_000, 'tls_host' => null],
        ['src_ip' => '10.10.20.255', 'dst_ip' => '10.10.20.1', 'dst_port' => 137, 'protocol' => 'udp', 'rx_bytes' => 500, 'tx_bytes' => 500, 'tls_host' => null],
        ['src_ip' => '8.8.8.8', 'dst_ip' => '192.168.25.201', 'dst_port' => 53, 'protocol' => 'udp', 'rx_bytes' => 500, 'tx_bytes' => 500, 'tls_host' => null],
        ['src_ip' => $router->host, 'dst_ip' => '202.134.0.155', 'dst_port' => 53, 'protocol' => 'udp', 'rx_bytes' => 500, 'tx_bytes' => 500, 'tls_host' => null],
    ]);
    $mock->shouldReceive('fetchDnsCache')->andReturn([]);
    $mock->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 23.0, 'packet_loss_percent' => 0]);

    app()->instance(MikroTikClient::class, $mock);

    app(PollingService::class)->pollRouter($router);

    $aris = Device::where('ip_address', '192.168.25.36')->first();
    $client201 = Device::where('ip_address', '192.168.25.201')->first();

    expect($aris)->not->toBeNull();
    expect($aris->hostname)->toBe('IC Aris');
    expect($aris->bandwidth_limit_down)->toBe('1M');
    expect($client201)->not->toBeNull();
    expect($client201->is_online)->toBeTrue();
    expect($client201->last_rx_bytes)->toBe(12_000_000);
    expect($client201->current_rx_bps)->toBe(0);
    expect(Device::where('ip_address', '8.8.8.8')->exists())->toBeFalse();
    expect(Device::where('ip_address', '0.0.0.0')->exists())->toBeFalse();
    expect(Device::where('ip_address', '10.10.20.255')->exists())->toBeFalse();
    expect(DnsBypassEvent::where('source_ip', $router->host)->exists())->toBeFalse();
});

it('ignores catch-all firewall mangle counters that have no matcher so category stats stay accurate', function () {
    Queue::fake();

    ServiceCategory::create([
        'slug' => 'game-online',
        'name' => 'Game Online',
        'color' => '#ef4444',
        'domain_patterns' => ['*.roblox.com'],
        'firewall_rule_comment' => 'netwatch-cat-game',
        'is_active' => true,
    ]);

    $router = makeRouter();
    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 5, 'memory_used_mb' => 80, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.17']);
    $mock->shouldReceive('fetchInterfaces')->andReturn([]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([]);
    $mock->shouldReceive('fetchSimpleQueues')->andReturn([]);
    $mock->shouldReceive('fetchActiveConnections')->andReturn([]);
    $mock->shouldReceive('fetchDnsCache')->andReturn([]);
    $mock->shouldReceive('fetchFirewallCounters')->andReturn([
        ['comment' => 'netwatch-cat-game', 'bytes' => 5_000_000_000, 'packets' => 500_000, 'src_ip' => null, 'dst_address' => null, 'has_matcher' => false],
    ]);
    $mock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 12.0, 'packet_loss_percent' => 0]);

    app()->instance(MikroTikClient::class, $mock);

    app(PollingService::class)->pollRouter($router);
    app(PollingService::class)->pollRouter($router->fresh());

    expect(CategoryTrafficSample::where('router_id', $router->id)->count())->toBe(0);
});

it('does not inflate device fallback bandwidth when active connections close and total counter drops', function () {
    Queue::fake();

    $router = makeRouter();
    $device = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.25.128',
        'hostname' => 'PC-DOWNLOAD',
        'is_online' => true,
        'last_rx_bytes' => 100_000_000,
        'last_tx_bytes' => 10_000_000,
    ]);

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 5, 'memory_used_mb' => 80, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
    $mock->shouldReceive('fetchInterfaces')->andReturn([]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([
        ['ip' => '192.168.25.128', 'mac' => 'AA:BB:CC:DD:EE:99', 'hostname' => 'PC-DOWNLOAD', 'active' => true],
    ]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([]);
    $mock->shouldReceive('fetchSimpleQueues')->andReturn([]);
    // Large connection closed: remaining active total dropped from 100MB -> 25MB.
    $mock->shouldReceive('fetchActiveConnections')->andReturn([
        ['src_ip' => '192.168.25.128', 'dst_ip' => '142.250.1.1', 'dst_port' => 443, 'protocol' => 'tcp', 'rx_bytes' => 25_000_000, 'tx_bytes' => 2_000_000, 'tls_host' => null],
    ]);
    $mock->shouldReceive('fetchDnsCache')->andReturn([]);
    $mock->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mock->shouldReceive('fetchAddressListIps')->andReturn([
        'netwatch-blocked' => [],
        'netwatch-block-game-sosmed' => [],
        'netwatch-only-chat-google' => [],
    ]);
    $mock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 12.0, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $mock);

    app(PollingService::class)->pollRouter($router);

    expect($device->fresh()->current_rx_bps)->toBe(0);
    expect($device->fresh()->last_rx_bytes)->toBe(25_000_000);
    expect(DeviceTrafficSample::where('device_id', $device->id)->count())->toBe(0);
});

it('reconciles blocked and access_profile states two-way from MikroTik address-lists while preserving paused work-hours schedules', function () {
    Queue::fake();

    $router = makeRouter();
    $addedInWinbox = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.88.61',
        'is_online' => true,
        'access_profile' => Device::PROFILE_NORMAL,
    ]);
    $removedInWinbox = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.88.62',
        'is_online' => true,
        'is_blocked' => true,
        'access_profile' => Device::PROFILE_ONLY_CHAT_GOOGLE,
        'access_profile_schedule' => Device::SCHEDULE_ALWAYS,
        'access_profile_enforced' => true,
    ]);
    $pausedWorkHours = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.88.63',
        'is_online' => true,
        'access_profile' => Device::PROFILE_BLOCK_GAME_SOSMED,
        'access_profile_schedule' => Device::SCHEDULE_WORK_HOURS,
        'access_profile_enforced' => false,
    ]);

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 5, 'memory_used_mb' => 80, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
    $mock->shouldReceive('fetchInterfaces')->andReturn([]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([]);
    $mock->shouldReceive('fetchSimpleQueues')->andReturn([]);
    $mock->shouldReceive('fetchActiveConnections')->andReturn([]);
    $mock->shouldReceive('fetchDnsCache')->andReturn([]);
    $mock->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mock->shouldReceive('fetchAddressListIps')->andReturn([
        'netwatch-blocked' => [],
        'netwatch-block-game-sosmed' => ['192.168.88.61'],
        'netwatch-only-chat-google' => [],
    ]);
    $mock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 10.0, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $mock);

    app(PollingService::class)->pollRouter($router);

    expect($addedInWinbox->fresh()->access_profile)->toBe(Device::PROFILE_BLOCK_GAME_SOSMED);
    expect($addedInWinbox->fresh()->access_profile_enforced)->toBeTrue();

    expect($removedInWinbox->fresh()->is_blocked)->toBeFalse();
    expect($removedInWinbox->fresh()->access_profile)->toBe(Device::PROFILE_NORMAL);

    // Paused work-hours schedule must stay preserved outside work hours.
    expect($pausedWorkHours->fresh()->access_profile)->toBe(Device::PROFILE_BLOCK_GAME_SOSMED);
    expect($pausedWorkHours->fresh()->access_profile_schedule)->toBe(Device::SCHEDULE_WORK_HOURS);
    expect($pausedWorkHours->fresh()->access_profile_enforced)->toBeFalse();
});

it('classifies game ports, MikroTik TLS category lists, shared cross-router DNS, and protects large Game/Streaming from Download Besar hijack', function () {
    Queue::fake();

    $game = ServiceCategory::create(['slug' => 'game-online', 'name' => 'Game Online', 'color' => '#ef4444', 'domain_patterns' => ['*.moonton.com', '*.steamcontent.com'], 'is_active' => true]);
    $stream = ServiceCategory::create(['slug' => 'streaming', 'name' => 'Streaming Video', 'color' => '#06b6d4', 'domain_patterns' => ['youtubei.googleapis.com'], 'is_active' => true]);
    $download = ServiceCategory::create(['slug' => 'download-besar', 'name' => 'Download Besar', 'color' => '#8b5cf6', 'domain_patterns' => [], 'is_active' => true]);
    ServiceCategory::create(['slug' => 'lainnya', 'name' => 'Lainnya', 'color' => '#10b981', 'domain_patterns' => [], 'is_active' => true]);

    $routerA = makeRouter(['name' => 'MikroTik 236', 'host' => '172.31.253.236']);
    $routerB = makeRouter(['name' => 'MikroTik 237', 'host' => '172.31.253.237']);

    // Router A resolves youtubei.googleapis.com in DNS cache and sees a Steam TLS IP in nw-cat-game.
    $mockA = Mockery::mock(MikroTikClient::class);
    $mockA->shouldReceive('fetchResource')->andReturn(['cpu_load' => 2, 'memory_used_mb' => 60, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
    $mockA->shouldReceive('fetchInterfaces')->andReturn([]);
    $mockA->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $mockA->shouldReceive('fetchArpEntries')->andReturn([]);
    $mockA->shouldReceive('fetchSimpleQueues')->andReturn([]);
    $mockA->shouldReceive('fetchActiveConnections')->andReturn([]);
    $mockA->shouldReceive('fetchDnsCache')->andReturn(['142.250.199.10' => 'youtubei.googleapis.com']);
    $mockA->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mockA->shouldReceive('fetchAddressListIps')->andReturn([
        'netwatch-blocked' => [],
        'nw-dns-bypass' => [],
        'netwatch-block-game-sosmed' => [],
        'netwatch-only-chat-google' => [],
        'nw-cat-game' => ['155.133.248.34'],
        'nw-cat-streaming' => [],
        'nw-cat-sosmed' => [],
    ]);
    $mockA->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 10.0, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $mockA);
    app(PollingService::class)->pollRouter($routerA);

    // Router B has EMPTY DNS cache (internal AD DNS topology) yet receives 80MB YouTube, TLS game IP, UDP game port, and 80MB generic IP.
    $protectedDns = Device::create([
        'router_id' => $routerB->id,
        'ip_address' => '192.168.25.246',
        'hostname' => 'AD-DNS',
        'is_protected' => true,
        'is_online' => true,
    ]);

    $mockB = Mockery::mock(MikroTikClient::class);
    $mockB->shouldReceive('fetchResource')->andReturn(['cpu_load' => 3, 'memory_used_mb' => 50, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
    $mockB->shouldReceive('fetchInterfaces')->andReturn([]);
    $mockB->shouldReceive('fetchDhcpLeases')->andReturn([
        ['ip' => '192.168.48.50', 'mac' => 'AA:BB:CC:00:00:50', 'hostname' => 'HP-GAMER', 'active' => true],
        ['ip' => '192.168.48.51', 'mac' => 'AA:BB:CC:00:00:51', 'hostname' => 'HP-DOH', 'active' => true],
    ]);
    $mockB->shouldReceive('fetchArpEntries')->andReturn([]);
    $mockB->shouldReceive('fetchSimpleQueues')->andReturn([]);
    $mockB->shouldReceive('fetchActiveConnections')->andReturn([
        // 80 MB YouTube resolved via Router A's shared DNS cache -> MUST stay Streaming Video (not Download Besar!)
        ['src_ip' => '192.168.48.50', 'dst_ip' => '142.250.199.10', 'dst_port' => 443, 'protocol' => 'tcp', 'rx_bytes' => 80_000_000, 'tx_bytes' => 1_000_000],
        // 90 MB HTTPS Steam IP captured by nw-cat-game TLS list -> MUST stay Game Online
        ['src_ip' => '192.168.48.50', 'dst_ip' => '155.133.248.34', 'dst_port' => 443, 'protocol' => 'tcp', 'rx_bytes' => 90_000_000, 'tx_bytes' => 1_000_000],
        // Direct-IP Mobile Legends UDP 30001 -> MUST map to Game Online via game-port fallback
        ['src_ip' => '192.168.48.50', 'dst_ip' => '47.245.10.22', 'dst_port' => 30001, 'protocol' => 'udp', 'rx_bytes' => 12_000_000, 'tx_bytes' => 3_000_000],
        // 80 MB unknown direct IP -> SHOULD promote to Download Besar
        ['src_ip' => '192.168.48.50', 'dst_ip' => '198.51.100.88', 'dst_port' => 443, 'protocol' => 'tcp', 'rx_bytes' => 80_000_000, 'tx_bytes' => 500_000],
        // Protected internal DNS server querying root port 53 -> MUST NOT trigger DNS bypass
        ['src_ip' => '192.168.25.246', 'dst_ip' => '198.41.0.4', 'dst_port' => 53, 'protocol' => 'udp', 'rx_bytes' => 500, 'tx_bytes' => 200],
    ]);
    $mockB->shouldReceive('fetchDnsCache')->andReturn([]);
    $mockB->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mockB->shouldReceive('fetchAddressListIps')->andReturn([
        'netwatch-blocked' => [],
        'nw-dns-bypass' => ['192.168.48.51', '192.168.25.246'],
        'netwatch-block-game-sosmed' => [],
        'netwatch-only-chat-google' => [],
        'nw-cat-game' => [],
        'nw-cat-streaming' => [],
        'nw-cat-sosmed' => [],
    ]);
    $mockB->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 11.0, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $mockB);
    app(PollingService::class)->pollRouter($routerB);

    $ytAct = DomainActivity::where('router_id', $routerB->id)->where('domain', 'youtubei.googleapis.com')->first();
    expect($ytAct)->not->toBeNull();
    expect($ytAct->service_category_id)->toBe($stream->id);

    $tlsGameAct = DomainActivity::where('router_id', $routerB->id)->where('domain', '(game-https)')->first();
    expect($tlsGameAct)->not->toBeNull();
    expect($tlsGameAct->service_category_id)->toBe($game->id);

    $udpGameAct = DomainActivity::where('router_id', $routerB->id)->where('domain', 'game-udp:30001')->first();
    expect($udpGameAct)->not->toBeNull();
    expect($udpGameAct->service_category_id)->toBe($game->id);

    $bigGeneric = DomainActivity::where('router_id', $routerB->id)->where('domain', '(trafik-ip-langsung)')->first();
    expect($bigGeneric)->not->toBeNull();
    expect($bigGeneric->service_category_id)->toBe($download->id);

    // Protected AD DNS server must not be flagged, while HP-DOH from nw-dns-bypass must be flagged.
    expect(DnsBypassEvent::where('source_ip', '192.168.25.246')->exists())->toBeFalse();
    expect($protectedDns->fresh()->dns_bypass_suspected)->toBeFalse();
    expect(DnsBypassEvent::where('source_ip', '192.168.48.51')->exists())->toBeTrue();
    expect(Device::where('ip_address', '192.168.48.51')->first()->dns_bypass_suspected)->toBeTrue();
});

it('syncs MikroTik Simple Queue group membership onto devices and protects manual queues from deletion', function () {
    Queue::fake();

    $router = makeRouter(['name' => 'MikroTik 236', 'host' => '172.31.253.236']);
    $vipDevice = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.25.182',
        'is_online' => true,
    ]);
    $manualSingle = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.25.189',
        'is_online' => true,
        'queue_name' => '1.1 VIP & Manager',
        'bandwidth_limit_up' => '35M',
        'bandwidth_limit_down' => '140M',
    ]);

    $mock = Mockery::mock(RouterOsV6Client::class);
    $mock->shouldReceive('withReadSession')->andReturnUsing(fn ($r, $cb) => $cb());
    $mock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 2, 'memory_used_mb' => 60, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
    $mock->shouldReceive('fetchInterfaces')->andReturn([]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([]);
    $mock->shouldReceive('fetchSimpleQueues')->andReturn([
        [
            'name' => '1.1 VIP & Manager',
            'target_ip' => '192.168.25.189',
            'rx_bytes' => 1000,
            'tx_bytes' => 500,
            'max_limit_up' => '35M',
            'max_limit_down' => '140M',
        ],
    ]);
    $mock->shouldReceive('lastQueueGroups')->andReturn([
        '192.168.25.182' => '1.1 VIP & Server',
        '192.168.25.189' => '1.1 VIP & Manager',
    ]);
    $mock->shouldReceive('fetchActiveConnections')->andReturn([]);
    $mock->shouldReceive('fetchDnsCache')->andReturn([]);
    $mock->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mock->shouldReceive('fetchAddressListIps')->andReturn([
        'netwatch-blocked' => [],
        'nw-dns-bypass' => [],
        'netwatch-block-game-sosmed' => [],
        'netwatch-only-chat-google' => [],
        'nw-cat-game' => [],
        'nw-cat-streaming' => [],
        'nw-cat-sosmed' => [],
    ]);
    $mock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 10.0, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $mock);

    app(PollingService::class)->pollRouter($router);

    expect($vipDevice->fresh()->simple_queue_group)->toBe('1.1 VIP & Server');
    expect($manualSingle->fresh()->simple_queue_group)->toBe('1.1 VIP & Manager');

    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    expect(fn () => app(RouterControlService::class)->removeBandwidthLimit($admin, $manualSingle->fresh()))
        ->toThrow(DomainException::class);
});

it('refreshes existing DoH bypass events hourly from nw-dns-bypass, auto-clears stale flags after 24h, and clears flag when device is protected', function () {
    Queue::fake();

    $router = makeRouter(['name' => 'MikroTik 236', 'host' => '172.31.253.236']);
    $activeOffender = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.25.182',
        'is_online' => true,
        'dns_bypass_suspected' => true,
    ]);
    $oldEvent = DnsBypassEvent::create([
        'router_id' => $router->id,
        'device_id' => $activeOffender->id,
        'source_ip' => '192.168.25.182',
        'bypass_type' => DnsBypassEvent::TYPE_DOH,
        'target_info' => '1.1.1.1:443',
        'hit_count' => 22,
        'first_detected_at' => now()->subDays(5),
        'last_detected_at' => now()->subDays(2),
    ]);

    $reformedDevice = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.25.190',
        'is_online' => true,
        'dns_bypass_suspected' => true,
    ]);
    DnsBypassEvent::create([
        'router_id' => $router->id,
        'device_id' => $reformedDevice->id,
        'source_ip' => '192.168.25.190',
        'bypass_type' => DnsBypassEvent::TYPE_DOH,
        'target_info' => '1.1.1.1:443',
        'hit_count' => 3,
        'first_detected_at' => now()->subDays(4),
        'last_detected_at' => now()->subDays(2),
    ]);

    $mock = Mockery::mock(RouterOsV6Client::class);
    $mock->shouldReceive('withReadSession')->andReturnUsing(fn ($r, $cb) => $cb());
    $mock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 2, 'memory_used_mb' => 60, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
    $mock->shouldReceive('fetchInterfaces')->andReturn([]);
    $mock->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $mock->shouldReceive('fetchArpEntries')->andReturn([]);
    $mock->shouldReceive('fetchSimpleQueues')->andReturn([]);
    $mock->shouldReceive('lastQueueGroups')->andReturn([]);
    $mock->shouldReceive('fetchActiveConnections')->andReturn([]);
    $mock->shouldReceive('fetchDnsCache')->andReturn([]);
    $mock->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $mock->shouldReceive('fetchAddressListIps')->andReturn([
        'netwatch-blocked' => [],
        'nw-dns-bypass' => ['192.168.25.182'],
        'netwatch-block-game-sosmed' => [],
        'netwatch-only-chat-google' => [],
        'nw-cat-game' => [],
        'nw-cat-streaming' => [],
        'nw-cat-sosmed' => [],
    ]);
    $mock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 10.0, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $mock);

    // 1st poll: refreshes 192.168.25.182 (22 -> 23) and auto-clears stale 192.168.25.190 (>24h old).
    app(PollingService::class)->pollRouter($router);
    expect($oldEvent->fresh()->hit_count)->toBe(23);
    expect($oldEvent->fresh()->last_detected_at->isToday())->toBeTrue();
    expect($activeOffender->fresh()->dns_bypass_suspected)->toBeTrue();
    expect($reformedDevice->fresh()->dns_bypass_suspected)->toBeFalse();

    // 2nd immediate poll: must NOT double-increment within the same 55-minute window.
    app(PollingService::class)->pollRouter($router->fresh());
    expect($oldEvent->fresh()->hit_count)->toBe(23);

    // Marking the device protected via controller clears dns_bypass_suspected immediately.
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    actingAs($admin)
        ->patch("/devices/{$activeOffender->id}", ['custom_label' => 'MGR EDP LIKIN', 'is_protected' => true])
        ->assertRedirect();
    expect($activeOffender->fresh()->is_protected)->toBeTrue();
    expect($activeOffender->fresh()->dns_bypass_suspected)->toBeFalse();
});

it('clears stale single-host queue limits when removed on MikroTik and preserves them when queue read fails', function () {
    Queue::fake();

    $router = makeRouter(['name' => 'MikroTik 236', 'host' => '172.31.253.236']);
    $stale = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.25.53',
        'is_online' => true,
        'queue_name' => 'netwatch-192.168.25.53',
        'bandwidth_limit_up' => '1M',
        'bandwidth_limit_down' => '1M',
    ]);
    $kept = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.25.88',
        'is_online' => true,
        'queue_name' => 'netwatch-192.168.25.88',
        'bandwidth_limit_up' => '2M',
        'bandwidth_limit_down' => '5M',
    ]);

    // 1. Transient failure fetching queues must NOT wipe DB limits.
    $failMock = Mockery::mock(RouterOsV6Client::class);
    $failMock->shouldReceive('withReadSession')->andReturnUsing(fn ($r, $cb) => $cb());
    $failMock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 2, 'memory_used_mb' => 60, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
    $failMock->shouldReceive('fetchInterfaces')->andReturn([]);
    $failMock->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $failMock->shouldReceive('fetchArpEntries')->andReturn([]);
    $failMock->shouldReceive('fetchSimpleQueues')->andThrow(new RuntimeException('timeout'));
    $failMock->shouldReceive('lastQueueGroups')->andReturn(null);
    $failMock->shouldReceive('fetchActiveConnections')->andReturn([]);
    $failMock->shouldReceive('fetchDnsCache')->andReturn([]);
    $failMock->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $failMock->shouldReceive('fetchAddressListIps')->andReturn([]);
    $failMock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 10.0, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $failMock);

    app(PollingService::class)->pollRouter($router);
    expect($stale->fresh()->bandwidth_limit_down)->toBe('1M');
    expect($kept->fresh()->bandwidth_limit_down)->toBe('5M');

    // 2. Successful poll with only .88 queued clears stale .53 limit while keeping .88 intact.
    $okMock = Mockery::mock(RouterOsV6Client::class);
    $okMock->shouldReceive('withReadSession')->andReturnUsing(fn ($r, $cb) => $cb());
    $okMock->shouldReceive('fetchResource')->andReturn(['cpu_load' => 2, 'memory_used_mb' => 60, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
    $okMock->shouldReceive('fetchInterfaces')->andReturn([]);
    $okMock->shouldReceive('fetchDhcpLeases')->andReturn([]);
    $okMock->shouldReceive('fetchArpEntries')->andReturn([]);
    $okMock->shouldReceive('fetchSimpleQueues')->andReturn([
        [
            'name' => 'netwatch-192.168.25.88',
            'target_ip' => '192.168.25.88',
            'rx_bytes' => 5000,
            'tx_bytes' => 1000,
            'max_limit_up' => '2M',
            'max_limit_down' => '5M',
        ],
    ]);
    $okMock->shouldReceive('lastQueueGroups')->andReturn([]);
    $okMock->shouldReceive('fetchActiveConnections')->andReturn([]);
    $okMock->shouldReceive('fetchDnsCache')->andReturn([]);
    $okMock->shouldReceive('fetchFirewallCounters')->andReturn([]);
    $okMock->shouldReceive('fetchAddressListIps')->andReturn([]);
    $okMock->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 10.0, 'packet_loss_percent' => 0]);
    app()->instance(MikroTikClient::class, $okMock);

    app(PollingService::class)->pollRouter($router->fresh());
    expect($stale->fresh()->queue_name)->toBeNull();
    expect($stale->fresh()->bandwidth_limit_up)->toBeNull();
    expect($stale->fresh()->bandwidth_limit_down)->toBeNull();
    expect($kept->fresh()->queue_name)->toBe('netwatch-192.168.25.88');
    expect($kept->fresh()->bandwidth_limit_down)->toBe('5M');
});

it('treats first active-connection fallback reading for a new device as baseline without a fake Mbps spike', function () {
    Queue::fake();

    $router = makeRouter(['name' => 'MikroTik 236', 'host' => '172.31.253.236']);

    $makeMock = function (int $rxBytes) {
        $m = Mockery::mock(MikroTikClient::class);
        $m->shouldReceive('fetchResource')->andReturn(['cpu_load' => 5, 'memory_used_mb' => 60, 'memory_total_mb' => 1024, 'uptime' => '1d', 'version' => '6.49.24']);
        $m->shouldReceive('fetchInterfaces')->andReturn([]);
        $m->shouldReceive('fetchDhcpLeases')->andReturn([]);
        $m->shouldReceive('fetchArpEntries')->andReturn([]);
        $m->shouldReceive('fetchSimpleQueues')->andReturn([]);
        $m->shouldReceive('fetchActiveConnections')->andReturn([
            ['src_ip' => '192.168.25.111', 'dst_ip' => '142.250.1.1', 'dst_port' => 443, 'protocol' => 'tcp', 'rx_bytes' => $rxBytes, 'tx_bytes' => 100_000, 'tls_host' => null],
        ]);
        $m->shouldReceive('fetchDnsCache')->andReturn([]);
        $m->shouldReceive('fetchFirewallCounters')->andReturn([]);
        $m->shouldReceive('fetchAddressListIps')->andReturn([]);
        $m->shouldReceive('pingHost')->andReturn(['reachable' => true, 'latency_ms' => 10.0, 'packet_loss_percent' => 0]);

        return $m;
    };

    // 1st poll: brand-new device with already-open 100MB connection -> baseline only (0 bps, no fake sample).
    app()->instance(MikroTikClient::class, $makeMock(100_000_000));
    app(PollingService::class)->pollRouter($router);
    $dev = Device::where('ip_address', '192.168.25.111')->firstOrFail();
    expect($dev->last_rx_bytes)->toBe(100_000_000);
    expect($dev->current_rx_bps)->toBe(0);
    expect(DeviceTrafficSample::where('device_id', $dev->id)->count())->toBe(0);

    // 2nd poll: +15MB over 60s -> real 2 Mbps rate recorded.
    app()->instance(MikroTikClient::class, $makeMock(115_000_000));
    app(PollingService::class)->pollRouter($router->fresh());
    expect($dev->fresh()->current_rx_bps)->toBe(2_000_000);
    expect(DeviceTrafficSample::where('device_id', $dev->id)->count())->toBe(1);
});
