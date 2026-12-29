<?php

use App\Contracts\MikroTikClient;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Router;
use App\Models\User;
use App\Services\RouterControlService;
use App\Services\RouterOsScriptGenerator;
use Illuminate\Support\Carbon;

use function Pest\Laravel\actingAs;

function seedControlScenario(): array
{
    $admin = User::factory()->admin()->create();
    $tech = User::factory()->technician()->create();

    $router = Router::create([
        'name' => 'MikroTik Utama',
        'host' => '192.168.88.1',
        'port' => 8728,
        'read_username' => 'secret_reader',
        'read_password' => 'super_secret_read_pw',
        'write_username' => 'secret_writer',
        'write_password' => 'super_secret_write_pw',
        'wan_interface' => 'ether1',
        'wan_capacity_mbps' => 100,
        'technician_max_block_minutes' => 30,
        'status' => 'online',
        'is_active' => true,
    ]);

    $device = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.88.50',
        'hostname' => 'PC-STAFF',
        'is_online' => true,
        'is_protected' => false,
    ]);

    $protected = Device::create([
        'router_id' => $router->id,
        'ip_address' => '192.168.88.10',
        'hostname' => 'SRV-ERP',
        'is_online' => true,
        'is_protected' => true,
    ]);

    return [$admin, $tech, $router, $device, $protected];
}

it('enforces RBAC, protected devices, and writes immutable audit logs for router controls', function () {
    [$admin, $tech, $router, $device, $protected] = seedControlScenario();

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('setSimpleQueueLimit')
        ->once()
        ->with(Mockery::on(fn (Router $r) => $r->id === $router->id), '192.168.88.50', 'netwatch-192.168.88.50', '5M', '10M');
    $mock->shouldReceive('addBlockedAddress')
        ->once()
        ->with(Mockery::on(fn (Router $r) => $r->id === $router->id), '192.168.88.50', Mockery::type('string'), 20);
    app()->instance(MikroTikClient::class, $mock);

    // Technician is forbidden from setting bandwidth limits (FR-12).
    actingAs($tech)
        ->post("/devices/{$device->id}/limit", ['max_limit_up' => '5M', 'max_limit_down' => '10M'])
        ->assertForbidden();

    // Admin applies bandwidth limit successfully and audit log is recorded.
    actingAs($admin)
        ->post("/devices/{$device->id}/limit", ['max_limit_up' => '5M', 'max_limit_down' => '10M', 'reason' => 'Adil'])
        ->assertSessionHas('success');

    expect($device->fresh()->bandwidth_limit_down)->toBe('10M');
    expect(AuditLog::where('action', 'limit_bandwidth')->where('result', 'success')->exists())->toBeTrue();

    // Technician cannot block permanently or beyond technician_max_block_minutes (30 min).
    actingAs($tech)
        ->post("/devices/{$device->id}/block", ['reason' => 'Spam', 'duration_minutes' => 120])
        ->assertSessionHas('error');
    expect($device->fresh()->is_blocked)->toBeFalse();

    // Technician CAN temporarily block within limit (20 <= 30 min).
    actingAs($tech)
        ->post("/devices/{$device->id}/block", ['reason' => 'Torrent', 'duration_minutes' => 20])
        ->assertSessionHas('success');
    expect($device->fresh()->is_blocked)->toBeTrue();

    // Technician cannot unblock (Admin only).
    actingAs($tech)->post("/devices/{$device->id}/unblock")->assertForbidden();

    // Protected device cannot be blocked or limited even by Admin (NFR Keamanan).
    actingAs($admin)
        ->post("/devices/{$protected->id}/block", ['reason' => 'Oops'])
        ->assertSessionHas('error');
    expect($protected->fresh()->is_blocked)->toBeFalse();
});

it('records audit log when viewing device activity and guarantees audit log immutability', function () {
    [$admin, , , $device] = seedControlScenario();

    actingAs($admin)->get("/activities/device/{$device->id}")->assertOk();

    $log = AuditLog::where('action', 'view_user_activity')->first();
    expect($log)->not->toBeNull();

    // AuditLog must throw LogicException on update or delete (FR-14).
    expect(fn () => $log->update(['notes' => 'tampered']))->toThrow(LogicException::class);
    expect(fn () => $log->delete())->toThrow(LogicException::class);
});

it('never leaks encrypted router credentials to UI or serialization', function () {
    [$admin, , $router] = seedControlScenario();

    $serialized = json_encode($router->toArray());
    expect($serialized)->not->toContain('super_secret_read_pw');
    expect($serialized)->not->toContain('super_secret_write_pw');

    $response = actingAs($admin)->get('/settings/router');
    $response->assertOk();
    expect($response->getContent())->not->toContain('super_secret_read_pw');
    expect($response->getContent())->not->toContain('super_secret_write_pw');
});

it('applies Pola A and Pola B access profiles with RBAC, protection guard, filtering, and audit logs', function () {
    [$admin, $tech, $router, $device, $protected] = seedControlScenario();

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('setAccessProfileAddress')
        ->once()
        ->with(Mockery::on(fn (Router $r) => $r->id === $router->id), '192.168.88.50', Device::PROFILE_BLOCK_GAME_SOSMED, Mockery::type('string'));
    $mock->shouldReceive('setAccessProfileAddress')
        ->once()
        ->with(Mockery::on(fn (Router $r) => $r->id === $router->id), '192.168.88.50', Device::PROFILE_ONLY_CHAT_GOOGLE, Mockery::type('string'));
    $mock->shouldReceive('setAccessProfileAddress')
        ->once()
        ->with(Mockery::on(fn (Router $r) => $r->id === $router->id), '192.168.88.50', Device::PROFILE_NORMAL, Mockery::type('string'));
    app()->instance(MikroTikClient::class, $mock);

    // Technician cannot change access profiles.
    actingAs($tech)
        ->post("/devices/{$device->id}/access-profile", ['access_profile' => Device::PROFILE_BLOCK_GAME_SOSMED])
        ->assertForbidden();

    // Protected device cannot be restricted even by Admin.
    actingAs($admin)
        ->post("/devices/{$protected->id}/access-profile", ['access_profile' => Device::PROFILE_ONLY_CHAT_GOOGLE])
        ->assertSessionHas('error');
    expect($protected->fresh()->access_profile)->toBe(Device::PROFILE_NORMAL);

    // Admin applies Pola A (Blokir Game & Sosmed).
    actingAs($admin)
        ->post("/devices/{$device->id}/access-profile", [
            'access_profile' => Device::PROFILE_BLOCK_GAME_SOSMED,
            'reason' => 'Fokus jam kerja',
        ])
        ->assertSessionHas('success');
    expect($device->fresh()->access_profile)->toBe(Device::PROFILE_BLOCK_GAME_SOSMED);
    expect($device->fresh()->access_profile_reason)->toBe('Fokus jam kerja');

    // Admin switches to Pola B (Hanya WA, Telegram & Google).
    actingAs($admin)
        ->post("/devices/{$device->id}/access-profile", [
            'access_profile' => Device::PROFILE_ONLY_CHAT_GOOGLE,
            'reason' => 'PC operasional gudang',
        ])
        ->assertSessionHas('success');
    expect($device->fresh()->access_profile)->toBe(Device::PROFILE_ONLY_CHAT_GOOGLE);

    // Devices index filter by access profile returns only matching device.
    $filtered = actingAs($admin)
        ->get('/devices?status=only_chat_google')
        ->assertOk()
        ->inertiaProps('devices.data');
    expect(collect($filtered)->pluck('ip_address')->all())->toBe(['192.168.88.50']);

    // Admin resets back to Normal -> clears reason & records audit logs.
    actingAs($admin)
        ->post("/devices/{$device->id}/access-profile", ['access_profile' => Device::PROFILE_NORMAL])
        ->assertSessionHas('success');
    expect($device->fresh()->access_profile)->toBe(Device::PROFILE_NORMAL);
    expect($device->fresh()->access_profile_reason)->toBeNull();
    expect(AuditLog::where('action', 'set_access_profile')->where('result', 'success')->count())->toBe(3);
});

it('enforces and relaxes work-hours scheduled access profiles automatically based on router schedule', function () {
    [$admin, , $router, $device] = seedControlScenario();
    $router->update([
        'work_hours_start' => '08:00',
        'work_hours_end' => '17:00',
        'work_hours_days' => [1, 2, 3, 4, 5],
    ]);

    // Simulate Wednesday 20:00 WIB (outside work hours): saving work_hours profile stores config but writes NORMAL to router.
    Carbon::setTestNow(Carbon::create(2026, 12, 16, 20, 0, 0, 'Asia/Jakarta'));

    $mock = Mockery::mock(MikroTikClient::class);
    $mock->shouldReceive('setAccessProfileAddress')
        ->once()
        ->with(Mockery::on(fn (Router $r) => $r->id === $router->id), '192.168.88.50', Device::PROFILE_NORMAL, Mockery::type('string'));
    $mock->shouldReceive('setAccessProfileAddress')
        ->once()
        ->with(Mockery::on(fn (Router $r) => $r->id === $router->id), '192.168.88.50', Device::PROFILE_BLOCK_GAME_SOSMED, Mockery::type('string'));
    $mock->shouldReceive('setAccessProfileAddress')
        ->once()
        ->with(Mockery::on(fn (Router $r) => $r->id === $router->id), '192.168.88.50', Device::PROFILE_NORMAL, Mockery::type('string'));
    app()->instance(MikroTikClient::class, $mock);

    actingAs($admin)
        ->post("/devices/{$device->id}/access-profile", [
            'access_profile' => Device::PROFILE_BLOCK_GAME_SOSMED,
            'access_profile_schedule' => Device::SCHEDULE_WORK_HOURS,
            'reason' => 'Otomatis jam kerja',
        ])
        ->assertSessionHas('success');

    expect($device->fresh()->access_profile)->toBe(Device::PROFILE_BLOCK_GAME_SOSMED);
    expect($device->fresh()->access_profile_schedule)->toBe(Device::SCHEDULE_WORK_HOURS);
    expect($device->fresh()->access_profile_enforced)->toBeFalse();

    // Advance to Thursday 09:00 WIB (inside work hours) -> scheduler enforces Pola A automatically.
    Carbon::setTestNow(Carbon::create(2026, 12, 17, 9, 0, 0, 'Asia/Jakarta'));
    expect(app(RouterControlService::class)->syncScheduledAccessProfiles($router->fresh()))->toBe(1);
    expect($device->fresh()->access_profile_enforced)->toBeTrue();

    // Advance to Thursday 18:00 WIB (outside work hours) -> scheduler relaxes Pola A automatically.
    Carbon::setTestNow(Carbon::create(2026, 12, 17, 18, 0, 0, 'Asia/Jakarta'));
    expect(app(RouterControlService::class)->syncScheduledAccessProfiles($router->fresh()))->toBe(1);
    expect($device->fresh()->access_profile_enforced)->toBeFalse();

    Carbon::setTestNow();
});

it('generates hardened MikroTik setup scripts that restrict DNS redirect to LAN and drop WAN DNS input', function () {
    config()->set('netwatch.trusted_dns_servers', ['192.168.25.246', '192.168.25.237']);

    $router = new Router(['name' => 'Cabang Baru', 'host' => '172.31.253.239', 'port' => 8728, 'use_ssl' => false]);
    $script = app(RouterOsScriptGenerator::class)->generate($router, '192.168.25.50');

    expect($script)->toContain('in-interface-list=LAN protocol=udp dst-port=53 action=redirect');
    expect($script)->toContain('in-interface-list=LAN protocol=tcp dst-port=53 action=redirect');
    expect($script)->toContain('src-address-list=!netwatch-trusted-dns');
    expect($script)->toContain('list=netwatch-trusted-dns address=192.168.25.246');
    expect($script)->toContain('list=netwatch-trusted-dns address=192.168.25.237');
    expect($script)->toContain('chain=input in-interface-list=WAN protocol=udp dst-port=53 action=drop');
    expect($script)->toContain('address=149.112.112.112');
});
