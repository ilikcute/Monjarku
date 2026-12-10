<?php

namespace App\Services;

use App\Models\Router;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ActiveRouterResolver
{
    public const SESSION_KEY = 'netwatch.active_router';

    public const ALL = 'all';

    /**
     * Get all active routers ordered deterministically.
     *
     * @return Collection<int, Router>
     */
    public function activeRouters(): Collection
    {
        return Router::query()->where('is_active', true)->orderBy('id')->get();
    }

    /**
     * Return 'all' or a valid active router ID (int) based on query override or session state.
     */
    public function selection(Request $request): int|string
    {
        $routers = $this->activeRouters();
        if ($routers->isEmpty()) {
            return self::ALL;
        }

        $requested = $request->query('router_id');
        if ($requested === self::ALL) {
            return self::ALL;
        }
        if (is_numeric($requested) && $routers->contains('id', (int) $requested)) {
            return (int) $requested;
        }

        $saved = $request->session()->get(self::SESSION_KEY);
        if ($saved === self::ALL) {
            return $routers->count() > 1 ? self::ALL : (int) $routers->first()->id;
        }
        if (is_numeric($saved) && $routers->contains('id', (int) $saved)) {
            return (int) $saved;
        }

        // Default to 'all' when multiple active routers exist so all appear together immediately.
        return $routers->count() > 1 ? self::ALL : (int) $routers->first()->id;
    }

    public function setSelection(Request $request, string $value): int|string
    {
        if ($value === self::ALL) {
            $request->session()->put(self::SESSION_KEY, self::ALL);

            return self::ALL;
        }

        $router = Router::query()->where('is_active', true)->find((int) $value);
        if ($router) {
            $request->session()->put(self::SESSION_KEY, $router->id);

            return $router->id;
        }

        $fallback = $this->activeRouters()->first();
        $resolved = $fallback ? $fallback->id : self::ALL;
        $request->session()->put(self::SESSION_KEY, $resolved);

        return $resolved;
    }

    /**
     * Routers included in the current monitoring view (all active routers or the single selected one).
     *
     * @return Collection<int, Router>
     */
    public function resolveRouters(Request $request): Collection
    {
        $routers = $this->activeRouters();
        $selected = $this->selection($request);

        if ($selected === self::ALL) {
            return $routers;
        }

        $match = $routers->firstWhere('id', $selected);

        return $match ? collect([$match]) : $routers->take(1);
    }

    /**
     * Resolve a single focus router (the selected router, or the first active router when in 'all' mode).
     */
    public function resolveSingle(Request $request): ?Router
    {
        return $this->resolveRouters($request)->first();
    }
}
