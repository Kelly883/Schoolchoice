<?php

namespace App\Features\Monitoring\Controllers;

use App\Features\Monitoring\Services\ErrorReporter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * POST client-errors — browser error reports (no auth: errors happen
 * on public pages too). Config-gated OFF by default
 * (MONITORING_CLIENT_ERRORS); disabled answers 404 so the surface
 * does not exist until the operator turns it on. Throttled per IP,
 * strict validation with size caps, URLs stripped of query strings
 * (reset/verify tokens live there), sanitized log + webhook forward
 * via ErrorReporter. Always 204 on acceptance: the client can do
 * nothing with a richer answer.
 */
class ClientErrorController extends Controller
{
    public function store(Request $request, ErrorReporter $reporter): Response|JsonResponse
    {
        if (!config('monitoring.client_errors')) {
            return response()->json([
                'success' => false,
                'message' => 'Not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validated = $request->validate([
            'message' => 'required|string|max:1000',
            'source' => 'nullable|string|max:500',
            'line' => 'nullable|integer|min:0|max:1000000',
            'column' => 'nullable|integer|min:0|max:1000000',
            'stack' => 'nullable|string|max:4000',
            'url' => 'nullable|string|max:500',
            // Frontend reporter sends path + occurred_at instead of a
            // full URL; user_agent is taken from the header, not body.
            'path' => 'nullable|string|max:300',
            'occurred_at' => 'nullable|date',
            'release' => 'nullable|string|max:100',
        ]);

        $error = [
            'message' => $validated['message'],
            'source' => $this->stripQuery($validated['source'] ?? null),
            'line' => $validated['line'] ?? null,
            'column' => $validated['column'] ?? null,
            'stack' => $validated['stack'] ?? null,
            'url' => $this->stripQuery($validated['url'] ?? $validated['path'] ?? null),
            'release' => $validated['release'] ?? null,
        ];

        $context = [
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 300),
            'user_id' => $request->user()?->id,
        ];

        Log::warning('Client error reported', ErrorReporter::redact([
            ...$error,
            'stack' => isset($error['stack']) ? mb_substr($error['stack'], 0, 1000) : null,
            ...$context,
        ]));

        $reporter->reportClientError($error, $context);

        return response()->noContent();
    }

    /** Keep scheme/host/path only; query strings may carry tokens. */
    private function stripQuery(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $parts = parse_url(trim($url));
        if ($parts === false || !isset($parts['path'])) {
            // Not a parseable URL: keep only up to any '?'/'#'.
            return mb_substr(strtok($url, '?#') ?: $url, 0, 500);
        }

        $clean = ($parts['scheme'] ?? '') !== '' ? $parts['scheme'] . '://' : '';
        $clean .= $parts['host'] ?? '';
        $clean .= isset($parts['port']) ? ':' . $parts['port'] : '';
        $clean .= $parts['path'];

        return mb_substr($clean, 0, 500);
    }
}
