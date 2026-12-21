<?php

namespace App\Http\Middleware;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

class PreventRequestForgery extends Middleware
{
    // Unique XSRF cookie name prevents port-shared cookie collisions on the same LAN host/IP.
    public const XSRF_COOKIE_NAME = 'MONJARKU-XSRF-TOKEN';

    /**
     * @param  Request  $request
     * @param  array<string, mixed>  $config
     */
    protected function newCookie($request, $config): Cookie
    {
        return new Cookie(
            self::XSRF_COOKIE_NAME,
            $request->session()->token(),
            $this->availableAt(60 * (int) $config['lifetime']),
            $config['path'],
            $config['domain'],
            $config['secure'],
            false,
            false,
            $config['same_site'] ?? null,
            $config['partitioned'] ?? false,
        );
    }

    public static function serialized(): bool
    {
        return EncryptCookies::serialized(self::XSRF_COOKIE_NAME);
    }
}
