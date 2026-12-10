<?php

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
