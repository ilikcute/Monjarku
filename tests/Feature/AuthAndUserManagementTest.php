<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

it('allows login with email or username and records last_login_at', function () {
    $user = User::factory()->admin()->create([
        'username' => 'rahmad',
        'email' => 'rahmad@netwatch.local',
        'password' => Hash::make('secret123'),
    ]);

    post('/login', ['login' => 'rahmad', 'password' => 'secret123'])
        ->assertRedirect('/');

    assertAuthenticatedAs($user);
    expect($user->fresh()->last_login_at)->not->toBeNull();
});

it('blocks login for 15 minutes after 5 failed attempts and has no public registration', function () {
    User::factory()->admin()->create([
        'username' => 'admin',
        'password' => Hash::make('correct-password'),
    ]);

    get('/register')->assertNotFound();

    for ($i = 0; $i < 5; $i++) {
        post('/login', ['login' => 'admin', 'password' => 'wrong-password'])
            ->assertSessionHasErrors('login');
    }

    // 6th attempt even with right password must be throttled for 15 minutes (FR-01).
    post('/login', ['login' => 'admin', 'password' => 'correct-password'])
        ->assertSessionHasErrors('login');
    assertGuest();
});

it('prevents inactive users from logging in or continuing a session', function () {
    $inactive = User::factory()->technician()->inactive()->create([
        'username' => 'nonaktif',
        'password' => Hash::make('secret123'),
    ]);

    post('/login', ['login' => 'nonaktif', 'password' => 'secret123'])
        ->assertSessionHasErrors('login');
    assertGuest();

    actingAs($inactive)->get('/')->assertRedirect('/login');
});

it('enforces admin-only user management and keeps at least 1 active admin', function () {
    $admin = User::factory()->admin()->create();
    $tech = User::factory()->technician()->create();

    actingAs($tech)->get('/users')->assertForbidden();
    actingAs($tech)->post('/users', [
        'name' => 'Hacker',
        'username' => 'hacker',
        'email' => 'hacker@test.local',
        'password' => 'password123',
        'role' => 'admin',
        'is_active' => true,
    ])->assertForbidden();

    // Admin cannot demote or deactivate the sole active Admin (FR-02).
    actingAs($admin)->patch("/users/{$admin->id}", [
        'name' => $admin->name,
        'username' => $admin->username,
        'email' => $admin->email,
        'role' => 'teknisi',
        'is_active' => true,
    ])->assertSessionHas('error');

    expect($admin->fresh()->role)->toBe(User::ROLE_ADMIN);
});
