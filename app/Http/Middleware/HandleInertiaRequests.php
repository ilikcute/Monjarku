<?php

namespace App\Http\Middleware;

use App\Models\AlertEvent;
use App\Models\Router;
use App\Services\ActiveRouterResolver;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function __construct(private readonly ActiveRouterResolver $routerResolver) {}

    public function version(Request $request): ?string
    {
        $manifest = public_path('build/manifest.json');
        if (file_exists($manifest)) {
            return hash_file('xxh128', $manifest) ?: parent::version($request);
        }

        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'appName' => config('netwatch.app_name', 'NetWatch'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'role' => $user->role,
                    'is_admin' => $user->isAdmin(),
                    'last_login_at' => $user->last_login_at?->toIso8601String(),
                ] : null,
            ],
            'routerContext' => $user ? fn () => $this->routerContext($request) : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function routerContext(Request $request): array
    {
        $routers = $this->routerResolver->activeRouters();
        $selection = $this->routerResolver->selection($request);
        $routerIds = $selection === ActiveRouterResolver::ALL
            ? $routers->pluck('id')->all()
            : [$selection];

        $recentAlerts24h = $routerIds !== []
            ? AlertEvent::query()
                ->whereIn('router_id', $routerIds)
                ->where('event_type', 'triggered')
                ->where('created_at', '>=', now()->subHours(24))
                ->count()
            : 0;

        return [
            'selection' => $selection,
            'is_all' => $selection === ActiveRouterResolver::ALL && $routers->count() > 1,
            'online_count' => $routers->where('status', 'online')->count(),
            'total_count' => $routers->count(),
            'recent_alerts_24h' => $recentAlerts24h,
            'routers' => $routers->map(fn (Router $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'host' => $r->host,
                'status' => $r->status,
                'last_polled_at' => $r->last_polled_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
