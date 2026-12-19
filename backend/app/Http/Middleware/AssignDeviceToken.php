<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets a tamper-resistant HttpOnly; Secure; SameSite=Lax device token cookie (`remiblox_dtk`),
 * mirroring ChibiStore's device fingerprinting layer to block fake-order flooding even if
 * localStorage is cleared.
 */
class AssignDeviceToken
{
    public const COOKIE_NAME = 'remiblox_dtk';

    private const COOKIE_DAYS = 365;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up', 'api/payments/*', 'api/webhooks/*')) {
            return $next($request);
        }

        $token = $request->cookie(self::COOKIE_NAME);
        $isNew = false;

        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{40,128}$/', $token)) {
            $token = Str::random(64);
            $isNew = true;
        }

        $request->attributes->set('device_token', $token);

        $response = $next($request);

        if ($isNew && method_exists($response, 'withCookie')) {
            $response->withCookie(cookie(
                self::COOKIE_NAME,
                $token,
                self::COOKIE_DAYS * 24 * 60,
                '/',
                null,
                $request->isSecure(),
                true,  // HttpOnly
                false, // raw
                'Lax'  // SameSite
            ));
        }

        return $response;
    }

    public static function getDeviceHash(Request $request): ?string
    {
        $token = $request->attributes->get('device_token')
            ?? $request->cookie(self::COOKIE_NAME);

        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{40,128}$/', $token)) {
            return null;
        }

        $secret = (string) (config('app.key') ?: 'remiblox-device-secret');

        return hash_hmac('sha256', 'dtk|'.$token, $secret);
    }
}
