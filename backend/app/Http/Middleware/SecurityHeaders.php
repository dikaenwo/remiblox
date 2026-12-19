<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        // Strict zero-script CSP for JSON/binary API endpoints (prevents reflected XSS even if opened directly)
        if ($request->is('api/*') && ! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
        }

        // Prevent caching of sensitive admin, order, and payment responses
        if (
            $request->is('api/admin/*')
            || $request->is('api/orders*')
            || $request->is('api/payments/*')
            || $request->is('api/webhooks/*')
        ) {
            if (! str_starts_with((string) $response->headers->get('Content-Type', ''), 'image/')) {
                $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
                $response->headers->set('Pragma', 'no-cache');
            }
        }

        return $response;
    }
}
