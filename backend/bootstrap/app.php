<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        // No health: '/up' here — Laravel's built-in /up is a bare
        // liveness view that returns 200 during DB/Redis outages.
        // /up is registered in RouteServiceProvider pointing at the
        // same deep-health controller as /api/v1/health.
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Trust NO proxies by default: X-Forwarded-* headers from a
        // directly reachable backend are client-spoofable and would
        // bypass IP rate limiting. Only when TRUSTED_PROXIES is
        // explicitly set (proxy IP/CIDR list, or '*' solely when the
        // backend port is reachable only via the platform proxy) are
        // forwarded headers honoured. With config:cache it must be a
        // real environment variable, not only a .env entry.
        $trustedProxies = trim((string) env('TRUSTED_PROXIES', ''));
        $middleware->trustProxies(
            at: $trustedProxies === ''
                ? []
                : ($trustedProxies === '*'
                    ? '*'
                    : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))))),
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Health must answer during maintenance mode too (platform
        // checks use it to decide routing/restart); Laravel excepted
        // its built-in /up automatically, ours needs it explicitly.
        $middleware->preventRequestsDuringMaintenance(except: [
            'up',
            'api/v1/health',
        ]);

        // Security headers on every response (web + api).
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // Audit sensitive API operations (never blocks the request).
        $middleware->api(append: [
            \App\Http\Middleware\AuditLog::class,
        ]);

        $middleware->alias([
            'bearer' => \App\Http\Middleware\BearerTokenAuth::class,
            'role' => \App\Http\Middleware\RoleAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // API clients always get JSON errors, even without an Accept header.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
