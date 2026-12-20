<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Models\Session;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Carbon\Carbon;

class BearerTokenAuth
{
    /**
     * Handle an incoming request.
     * Validates Bearer token and checks idle timeout.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->extractToken($request);

        if (!$token) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication required.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $tokenHash = hash('sha256', $token);
        // No expires_at filter in the query: the deadline checks
        // below (absoluteExpiresAt honours a shortened expires_at)
        // must be what rejects an expired session, so clients get
        // SESSION_EXPIRED rather than a generic invalid-token 401.
        $session = Session::where('token_hash', $tokenHash)->first();

        if (!$session) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired token.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        // Absolute cap first: created_at + absolute timeout (clamped
        // expires_at). Exact deadline comparison — the previous
        // diffInMinutes() truncation let sessions live up to ~59s
        // past both deadlines.
        if (now()->gte($session->absoluteExpiresAt())) {
            $session->delete();
            return response()->json([
                'success' => false,
                'message' => 'Session expired.',
                'code' => 'SESSION_EXPIRED',
            ], 401);
        }

        // Idle deadline: last_activity_at + idle timeout.
        $lastActivity = Carbon::parse($session->last_activity_at ?? $session->created_at);

        if (now()->gte($session->idleExpiresAt())) {
            $session->delete();
            return response()->json([
                'success' => false,
                'message' => 'Session expired due to inactivity.',
                'code' => 'SESSION_EXPIRED',
            ], 401);
        }

        // Attach user to request
        $user = User::find($session->user_id);
        if (!$user) {
            $session->delete();
            return response()->json([
                'success' => false,
                'message' => 'User not found.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        // Disabled accounts lose access immediately, even with a
        // previously issued token (sessions are also revoked on disable).
        if ($user->isDisabled()) {
            $session->delete();
            return response()->json([
                'success' => false,
                'message' => 'This account has been disabled.',
                'code' => 'ACCOUNT_DISABLED',
            ], 403);
        }

        // Update last activity at most once a minute: writing on every
        // request is pure DB churn (idle timeout granularity is minutes).
        if ($lastActivity->diffInSeconds(now()) > 60) {
            $session->update(['last_activity_at' => now()]);
        }

        $request->setUserResolver(function () use ($user) {
            return $user;
        });
        // For session metadata (auth/me) without a second lookup.
        $request->attributes->set('auth_session', $session);

        return $next($request);
    }

    /**
     * Extract Bearer token from request.
     */
    private function extractToken(Request $request): ?string
    {
        $header = $request->header('Authorization', '');

        if (str_starts_with($header, 'Bearer ')) {
            return substr($header, 7);
        }

        return null;
    }
}
