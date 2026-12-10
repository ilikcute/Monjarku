<?php

use App\Contracts\MikroTikClient;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Router;
use App\Models\User;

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
