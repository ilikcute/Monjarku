<?php

use App\Http\Middleware\PreventRequestForgery;
use App\Models\User;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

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

it('isolates session and XSRF cookies under Monjarku-specific names and validates encrypted X-XSRF-TOKEN', function () {
    $response = get('/login');
    $response->assertOk();

    $cookies = collect($response->headers->getCookies())->keyBy(fn ($cookie) => $cookie->getName());

    expect($cookies->has('monjarku-session'))->toBeTrue();
    expect($cookies->has('MONJARKU-XSRF-TOKEN'))->toBeTrue();
    expect($cookies->has('laravel-session'))->toBeFalse();
    expect($cookies->has('XSRF-TOKEN'))->toBeFalse();

    // Verify encrypted MONJARKU-XSRF-TOKEN value passes PreventRequestForgery::tokensMatch() when sent via X-XSRF-TOKEN header.
    $encryptedXsrf = (string) $cookies->get('MONJARKU-XSRF-TOKEN')->getValue();
    $session = app('session.store');
    $request = Request::create('/login', 'POST');
    $request->setLaravelSession($session);
    $request->headers->set('X-XSRF-TOKEN', $encryptedXsrf);

    $middleware = new class(app(), app(Encrypter::class)) extends PreventRequestForgery
    {
        public function checkTokens(Request $request): bool
        {
            return $this->tokensMatch($request);
        }
    };

    expect($middleware->checkTokens($request))->toBeTrue();
});

it('recovers gracefully from 419 CSRF mismatch on Inertia requests with a 303 redirect and warning flash', function () {
    Route::middleware('web')->post('/_test-csrf-419', function () {
        throw new TokenMismatchException('CSRF token mismatch.');
    });

    $response = $this->from('/login')
        ->withHeader('X-Inertia', 'true')
        ->post('/_test-csrf-419');

    $response->assertStatus(303)
        ->assertRedirect('/login')
        ->assertSessionHas('warning');
});
