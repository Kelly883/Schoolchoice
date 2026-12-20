<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cache-Control for public (unauthenticated) GET content endpoints:
 * news, events, gallery, testimonials, school settings, calendar,
 * fee structures, class options. Content changes rarely and is the
 * same for every visitor, so a short shared-cache lifetime is safe
 * and takes load off the API. Only successful GET responses are
 * marked; errors and writes never are.
 */
class PublicCacheHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethod('GET') && $response->getStatusCode() === 200) {
            $response->headers->set('Cache-Control', 'public, max-age=60');
        }

        return $response;
    }
}
