<?php

namespace App\Providers;

use App\Contracts\MikroTikClient;
use App\Models\User;
use App\Services\MikroTik\RouterOsV6Client;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MikroTikClient::class, RouterOsV6Client::class);
    }

    public function boot(): void
    {
        // Server-side RBAC enforcement (FR-02, FR-12, FR-13, FR-15, NFR Keamanan).
        Gate::define('manage-users', fn (User $user): bool => $user->isAdmin());
        Gate::define('manage-router', fn (User $user): bool => $user->isAdmin());
        Gate::define('manage-categories', fn (User $user): bool => $user->isAdmin());
        Gate::define('manage-alerts', fn (User $user): bool => $user->isAdmin());
        Gate::define('label-devices', fn (User $user): bool => $user->isAdmin());
        Gate::define('limit-bandwidth', fn (User $user): bool => $user->isAdmin());
        Gate::define('manage-access-profile', fn (User $user): bool => $user->isAdmin());
        Gate::define('unblock-device', fn (User $user): bool => $user->isAdmin());
        Gate::define('block-device', fn (User $user): bool => $user->isAdmin() || $user->isTechnician());
        Gate::define('export-reports', fn (User $user): bool => $user->isAdmin());
    }
}
