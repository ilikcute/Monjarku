<?php

use App\Jobs\SendTelegramAlertJob;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\NotificationSetting;
use App\Models\Router;
use App\Models\TrafficMetric;
use App\Services\AlertEvaluatorService;
use App\Services\TelegramNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('evaluates alert rules with cooldown and emits resolved event when back to normal', function () {
    Queue::fake();

    $router = Router::create([
        'name' => 'Router Kantor',
        'host' => '192.168.88.1',
        'port' => 8728,
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 100,
        'status' => 'online',
        'cpu_load' => 92,
        'is_active' => true,
    ]);

    AlertRule::create([
        'router_id' => $router->id,
        'name' => 'CPU Router Tinggi',
        'metric_type' => AlertRule::METRIC_ROUTER_CPU,
        'threshold_value' => 80,
        'duration_minutes' => 1,
        'cooldown_minutes' => 15,
        'is_active' => true,
    ]);

    $evaluator = app(AlertEvaluatorService::class);

    // 1st evaluation triggers alert and dispatches Telegram job.
    $events1 = $evaluator->evaluate($router);
    expect($events1)->toHaveCount(1);
    expect($events1[0]->event_type)->toBe('triggered');
    Queue::assertPushed(SendTelegramAlertJob::class, 1);

    // 2nd immediate evaluation respects 15-minute cooldown -> no duplicate alert.
    $events2 = $evaluator->evaluate($router->fresh());
    expect($events2)->toHaveCount(0);
    Queue::assertPushed(SendTelegramAlertJob::class, 1);

    // CPU returns to normal -> emits resolved event (FR-16).
    $router->update(['cpu_load' => 25]);
    $events3 = $evaluator->evaluate($router->fresh());
    expect($events3)->toHaveCount(1);
    expect($events3[0]->event_type)->toBe('resolved');
    Queue::assertPushed(SendTelegramAlertJob::class, 2);
});

it('sends Telegram alert via Bot API and records delivery status', function () {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 101]], 200),
    ]);

    $router = Router::create([
        'name' => 'Router Kantor',
        'host' => '192.168.88.1',
        'port' => 8728,
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 100,
        'status' => 'offline',
        'is_active' => true,
    ]);

    NotificationSetting::create([
        'router_id' => $router->id,
        'telegram_bot_token' => '123456:TEST-TOKEN',
        'telegram_chat_id' => '-100999888',
        'telegram_enabled' => true,
    ]);

    $event = AlertEvent::create([
        'router_id' => $router->id,
        'event_type' => 'triggered',
        'severity' => 'critical',
        'title' => 'Router Offline',
        'message' => 'Router tidak merespons API.',
        'current_value' => 'OFFLINE',
        'telegram_status' => 'pending',
        'created_at' => now(),
    ]);

    (new SendTelegramAlertJob($event->id))->handle(app(TelegramNotifier::class));

    expect($event->fresh()->telegram_status)->toBe('sent');
    expect($event->fresh()->telegram_attempts)->toBe(1);
    Http::assertSent(fn ($req) => str_contains($req->url(), 'sendMessage') && str_contains($req['text'], 'Router Offline'));
});

it('requires sustained user bandwidth above threshold for duration_minutes before firing', function () {
    Queue::fake();

    $router = Router::create([
        'name' => 'Router Kantor',
        'host' => '192.168.88.2',
        'port' => 8728,
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 150,
        'polling_interval_seconds' => 60,
        'status' => 'online',
        'is_active' => true,
    ]);

    AlertRule::create([
        'router_id' => $router->id,
        'name' => 'User Melebihi Batas Bandwidth',
        'metric_type' => AlertRule::METRIC_USER_BANDWIDTH,
        'threshold_value' => 50,
        'duration_minutes' => 3,
        'cooldown_minutes' => 15,
        'is_active' => true,
    ]);

    $device = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.88.50',
        'hostname' => 'AP-Guest',
        'is_online' => true,
        'current_rx_bps' => 55_000_000,
        'current_tx_bps' => 2_000_000,
    ]);

    // Only 1 recent spike sample -> must NOT fire for 3-minute duration rule.
    DeviceTrafficSample::create([
        'router_id' => $router->id,
        'device_id' => $device->id,
        'rx_bytes_delta' => 400_000_000,
        'tx_bytes_delta' => 15_000_000,
        'rx_bps' => 55_000_000,
        'tx_bps' => 2_000_000,
        'recorded_at' => now(),
    ]);

    $evaluator = app(AlertEvaluatorService::class);
    expect($evaluator->evaluate($router))->toHaveCount(0);

    // Add 2 earlier consecutive samples above 50 Mbps -> now 3 full minutes sustained -> MUST fire.
    foreach ([1, 2] as $minutesAgo) {
        DeviceTrafficSample::create([
            'router_id' => $router->id,
            'device_id' => $device->id,
            'rx_bytes_delta' => 400_000_000,
            'tx_bytes_delta' => 15_000_000,
            'rx_bps' => 52_000_000,
            'tx_bps' => 1_000_000,
            'recorded_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    $events = $evaluator->evaluate($router->fresh());
    expect($events)->toHaveCount(1);
    expect($events[0]->event_type)->toBe('triggered');
    expect($events[0]->message)->toContain('selama 3 menit');
});

it('sums multi-WAN interface bandwidth per minute instead of averaging when evaluating WAN saturation alerts', function () {
    Queue::fake();

    $router = Router::create([
        'name' => 'MikroTik 237',
        'host' => '172.31.253.237',
        'port' => 8728,
        'wan_interface' => 'ether2-ISP1,ether9-ISP2',
        'wan_capacity_mbps' => 150,
        'status' => 'online',
        'is_active' => true,
    ]);

    AlertRule::create([
        'router_id' => $router->id,
        'name' => 'Bandwidth WAN Hampir Penuh',
        'metric_type' => AlertRule::METRIC_WAN_BANDWIDTH,
        'threshold_value' => 85,
        'duration_minutes' => 1,
        'cooldown_minutes' => 15,
        'is_active' => true,
    ]);

    $ts = now()->startOfMinute();
    // Combined load = 98 + 48 = 146 Mbps (97.3% of 150M). Averaging would falsely report 73 Mbps (48.7%).
    TrafficMetric::create([
        'router_id' => $router->id,
        'interface_name' => 'ether2-ISP1',
        'rx_bytes_counter' => 10_000,
        'tx_bytes_counter' => 2_000,
        'rx_bps' => 98_000_000,
        'tx_bps' => 5_000_000,
        'recorded_at' => $ts,
    ]);
    TrafficMetric::create([
        'router_id' => $router->id,
        'interface_name' => 'ether9-ISP2',
        'rx_bytes_counter' => 10_000,
        'tx_bytes_counter' => 2_000,
        'rx_bps' => 48_000_000,
        'tx_bps' => 3_000_000,
        'recorded_at' => $ts,
    ]);

    $events = app(AlertEvaluatorService::class)->evaluate($router);

    expect($events)->toHaveCount(1);
    expect($events[0]->event_type)->toBe('triggered');
    expect($events[0]->severity)->toBe('critical');
    expect($events[0]->current_value)->toBe('97.3%');
});

it('prevents DNS bypass 1-minute resolved spam, enforces WAN/CPU duration_minutes, and scopes metric-only evaluation', function () {
    Queue::fake();

    $start = Carbon::create(2026, 12, 16, 10, 0, 0, 'Asia/Jakarta');
    Carbon::setTestNow($start);

    try {
        $router = Router::create([
            'name' => 'MikroTik 236',
            'host' => '172.31.253.236',
            'port' => 8728,
            'wan_interface' => 'ether1',
            'wan_capacity_mbps' => 100,
            'status' => 'online',
            'cpu_load' => 91,
            'last_polled_at' => now(),
            'is_active' => true,
        ]);

        AlertRule::create([
            'router_id' => $router->id,
            'name' => 'Deteksi Bypass DNS',
            'metric_type' => AlertRule::METRIC_DNS_BYPASS,
            'threshold_value' => 1,
            'duration_minutes' => 1,
            'cooldown_minutes' => 15,
            'is_active' => true,
        ]);
        AlertRule::create([
            'router_id' => $router->id,
            'name' => 'Bandwidth WAN Penuh',
            'metric_type' => AlertRule::METRIC_WAN_BANDWIDTH,
            'threshold_value' => 85,
            'duration_minutes' => 3,
            'cooldown_minutes' => 15,
            'is_active' => true,
        ]);
        AlertRule::create([
            'router_id' => $router->id,
            'name' => 'CPU Tinggi',
            'metric_type' => AlertRule::METRIC_ROUTER_CPU,
            'threshold_value' => 80,
            'duration_minutes' => 3,
            'cooldown_minutes' => 15,
            'is_active' => true,
        ]);
        AlertRule::create([
            'router_id' => $router->id,
            'name' => 'Polling Mandek',
            'metric_type' => AlertRule::METRIC_POLLING_STALLED,
            'threshold_value' => 5,
            'duration_minutes' => 1,
            'cooldown_minutes' => 15,
            'is_active' => true,
        ]);

        DnsBypassEvent::create([
            'router_id' => $router->id,
            'source_ip' => '192.168.25.20',
            'bypass_type' => DnsBypassEvent::TYPE_DOH,
            'target_info' => '1.1.1.1:443',
            'hit_count' => 1,
            'first_detected_at' => now(),
            'last_detected_at' => now(),
        ]);

        // Only 1 WAN bucket above 85% -> must NOT fire for 3-minute duration rule.
        TrafficMetric::create([
            'router_id' => $router->id,
            'interface_name' => 'ether1',
            'rx_bytes_counter' => 10_000,
            'tx_bytes_counter' => 1_000,
            'rx_bps' => 92_000_000,
            'tx_bps' => 2_000_000,
            'recorded_at' => now(),
        ]);

        $evaluator = app(AlertEvaluatorService::class);

        // Scoped check-health evaluation only checks polling_stalled -> 0 events when router just polled.
        expect($evaluator->evaluate($router, [AlertRule::METRIC_POLLING_STALLED]))->toHaveCount(0);

        // Minute 0: only DNS bypass fires; WAN (1 bucket < 3) and CPU (0 min < 3) must wait.
        $ev0 = $evaluator->evaluate($router->fresh());
        expect($ev0)->toHaveCount(1);
        expect($ev0[0]->title)->toBe('Deteksi Bypass DNS');
        expect($ev0[0]->event_type)->toBe('triggered');

        // Minute 1: DNS bypass must NOT emit a false "resolved" 1 minute later; CPU still waiting.
        Carbon::setTestNow($start->copy()->addMinute());
        TrafficMetric::create([
            'router_id' => $router->id,
            'interface_name' => 'ether1',
            'rx_bytes_counter' => 20_000,
            'tx_bytes_counter' => 2_000,
            'rx_bps' => 93_000_000,
            'tx_bps' => 2_000_000,
            'recorded_at' => now(),
        ]);
        expect($evaluator->evaluate($router->fresh()))->toHaveCount(0);

        // Minute 2: now 3 consecutive WAN buckets & 3 minutes of high CPU -> both fire; DNS bypass still quiet.
        Carbon::setTestNow($start->copy()->addMinutes(2));
        TrafficMetric::create([
            'router_id' => $router->id,
            'interface_name' => 'ether1',
            'rx_bytes_counter' => 30_000,
            'tx_bytes_counter' => 3_000,
            'rx_bps' => 94_000_000,
            'tx_bps' => 2_000_000,
            'recorded_at' => now(),
        ]);
        $ev2 = $evaluator->evaluate($router->fresh());
        expect(collect($ev2)->pluck('title')->sort()->values()->all())
            ->toBe(['Bandwidth WAN Penuh', 'CPU Tinggi']);

        // Minute 16 (past 15m cooldown with no new DNS bypass) -> DNS bypass resolves cleanly once.
        Carbon::setTestNow($start->copy()->addMinutes(16));
        $router->update(['cpu_load' => 15]);
        $ev16 = $evaluator->evaluate($router->fresh());
        expect(collect($ev16)->where('event_type', 'resolved')->pluck('title')->contains('Deteksi Bypass DNS — Kembali Normal'))
            ->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});
