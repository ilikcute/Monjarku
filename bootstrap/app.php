<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as BasePreventRequestForgery;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(
            append: [
                HandleInertiaRequests::class,
                EnsureUserIsActive::class,
            ],
            replace: [
                BasePreventRequestForgery::class => PreventRequestForgery::class,
            ],
        );

        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => ($request->is('api/*') || $request->expectsJson()) && ! $request->hasHeader('X-Inertia'),
        );

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if (
                $response->getStatusCode() === 419
                && ! $request->is('api/*')
                && ($request->hasHeader('X-Inertia') || ! $request->expectsJson())
            ) {
                return back(303, [], $request->fullUrl())
                    ->with('warning', 'Sesi formulir telah diperbarui. Silakan coba lagi.');
            }

            return $response;
        });
    })->create();
