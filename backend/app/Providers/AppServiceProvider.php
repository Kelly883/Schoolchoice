<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // The `sessions` table is the API bearer-session store, not
        // Laravel's cookie-session table. SESSION_DRIVER=database would
        // point Laravel at a (renamed, non-existent) table and break
        // requests; refuse it loudly in production instead of failing
        // obscurely per-request. Use file/redis/array drivers.
        if (config('session.driver') === 'database') {
            $message = 'SESSION_DRIVER=database is not supported: the sessions table '
                . 'belongs to API bearer auth. Use SESSION_DRIVER=redis (production) or file.';
            if (app()->environment('production')) {
                throw new \RuntimeException($message);
            }
            \Illuminate\Support\Facades\Log::warning($message);
        }

        $this->configureRateLimiting();
    }

    /**
     * Named limiters used via `throttle:<name>` on public/auth routes.
     * Credential endpoints are keyed by email + IP (so one account cannot
     * be brute-forced from many addresses, and one address cannot spray
     * many accounts), with a looser per-IP ceiling alongside.
     */
    private function configureRateLimiting(): void
    {
        $tooMany = fn (Request $request, array $headers) => response()->json([
            'success' => false,
            'message' => 'Too many attempts. Please try again later.',
            'code' => 'TOO_MANY_REQUESTS',
        ], 429, $headers);

        // Bucket key for an email input. Non-string input (e.g. an
        // array-typed email) keys as empty instead of crashing the
        // throttle middleware with an array-to-string conversion —
        // validation then returns a clean 422. Plus-addressing is
        // stripped for every domain and dots are stripped for
        // Gmail/googlemail (where they are insignificant), so
        // victim+1@gmail.com, v.i.c.t.i.m@gmail.com and
        // victim@googlemail.com all draw on the victim's one bucket
        // instead of multiplying the mail/login budget.
        $emailKey = function (Request $request): string {
            $email = $request->input('email');
            if (!is_string($email)) {
                return '';
            }
            $email = strtolower(trim($email));
            $at = strrpos($email, '@');
            if ($at === false) {
                return $email;
            }
            $local = substr($email, 0, $at);
            $domain = substr($email, $at + 1);
            $local = explode('+', $local)[0];
            if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
                $local = str_replace('.', '', $local);
                $domain = 'gmail.com';
            }

            return $local . '@' . $domain;
        };

        $byEmailAndIp = fn (Request $request) => $emailKey($request) . '|' . $request->ip();

        // Per-email-only limit as well as email|IP: rotating IPs (or a
        // spoofed X-Forwarded-For if proxies were ever over-trusted)
        // must not reset the budget for one account.
        $byEmail = fn (Request $request) => 'email:' . $emailKey($request);

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by($byEmailAndIp($request))->response($tooMany),
            Limit::perMinute(10)->by($byEmail($request))->response($tooMany),
            Limit::perMinute(20)->by($request->ip())->response($tooMany),
        ]);

        RateLimiter::for('password-change', fn (Request $request) => [
            Limit::perMinute(5)->by($request->user() ? 'user:' . $request->user()->id : 'ip:' . $request->ip())->response($tooMany),
        ]);

        // NOTE: no 'health' limiter. GET /api/v1/health and /up must
        // answer 503 degraded when Redis/DB/limiter store is down;
        // throttle middleware backed by that same store 500s before
        // the controller runs. Health carries a fail-open
        // in-controller limiter and probes the limiter store itself
        // (HealthController). CACHE_LIMITER_STORE=database in
        // production additionally keeps every limiter below working
        // (shared, non-Redis) during a Redis outage.

        // Register: per-IP ceiling plus a per-email bound so rotating
        // source IPs cannot spray one address (repeated verification
        // mail / account-creation attempts against a victim email).
        // The register route ALSO carries throttle:mail-send below,
        // because a successful register sends verification mail and
        // must draw on the same shared mail budget as forgot/resend.
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(3)->by($byEmailAndIp($request))->response($tooMany),
            Limit::perMinute(5)->by($byEmail($request))->response($tooMany),
            Limit::perMinute(5)->by($request->ip())->response($tooMany),
        ]);

        // ONE shared bucket for every unauthenticated mail-sending
        // endpoint (password forgot, verification resend, and — via
        // stacked middleware on the route — register). Laravel keys
        // named-limiter buckets by limiter NAME (md5(name.key) in
        // ThrottleRequests), so the previous separate
        // 'email-resend'/'password-forgot' limiters each granted
        // 5/min to the same victim address: 10 mail/min combined,
        // more with register. A single name makes the per-email
        // limit a true combined bound: 5/min per address across all
        // of them, however the source IPs rotate. 5/min is far above
        // legitimate use (a user requesting a link a few times).
        RateLimiter::for('mail-send', fn (Request $request) => [
            Limit::perMinute(3)->by($byEmailAndIp($request))->response($tooMany),
            Limit::perMinute(5)->by($byEmail($request))->response($tooMany),
            Limit::perMinute(10)->by($request->ip())->response($tooMany),
        ]);

        RateLimiter::for('email-verify', fn (Request $request) => [
            Limit::perMinute(10)->by($byEmailAndIp($request))->response($tooMany),
            Limit::perMinute(30)->by($request->ip())->response($tooMany),
        ]);

        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute(5)->by($byEmailAndIp($request))->response($tooMany),
            Limit::perMinute(20)->by($request->ip())->response($tooMany),
        ]);

        RateLimiter::for('contact', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip())->response($tooMany),
        ]);

        // Browser client-error reports (unauthenticated, config-gated
        // in the controller): generous enough for a genuinely broken
        // page, bounded against log/queue flooding.
        RateLimiter::for('client-errors', fn (Request $request) => [
            Limit::perMinute(20)->by($request->ip())->response($tooMany),
        ]);

        // Public admissions application submit + tour booking.
        RateLimiter::for('public-submit', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip())->response($tooMany),
        ]);

        RateLimiter::for('application-track', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip())->response($tooMany),
        ]);

        // Payment gateway webhooks: generous (gateways burst on retries)
        // but bounded per IP. Signature checks do the real gating.
        RateLimiter::for('payment-webhook', fn (Request $request) => [
            Limit::perMinute(120)->by($request->ip())->response($tooMany),
        ]);

        // Refunds are money-out: tight per authenticated user (bearer
        // middleware runs first and sets the user resolver), IP fallback.
        $byUserOrIp = fn (Request $request) => $request->user()
            ? 'user:' . $request->user()->id
            : 'ip:' . $request->ip();

        RateLimiter::for('refund-request', fn (Request $request) => [
            Limit::perMinute(10)->by($byUserOrIp($request))->response($tooMany),
        ]);

        RateLimiter::for('refund-decision', fn (Request $request) => [
            Limit::perMinute(30)->by($byUserOrIp($request))->response($tooMany),
        ]);

        // Checkout creation / verification hit the gateway: bound per user.
        RateLimiter::for('payment-initialize', fn (Request $request) => [
            Limit::perMinute(20)->by($byUserOrIp($request))->response($tooMany),
        ]);

        RateLimiter::for('payment-verify', fn (Request $request) => [
            Limit::perMinute(30)->by($byUserOrIp($request))->response($tooMany),
        ]);

        // Authenticated-abuse bounds (final audit): uploads,
        // messaging and account-provisioning mail are per-user
        // (IP fallback for the tracking-authenticated applicant
        // upload, keyed with the application number so a shared
        // school NAT does not pool every applicant together).
        // Storage quotas (school settings) bound total bytes;
        // these bound request rate.
        RateLimiter::for('upload', fn (Request $request) => [
            Limit::perMinute(20)->by(
                $request->user()
                    ? 'user:' . $request->user()->id
                    : 'ip:' . $request->ip() . '|' . (is_string($request->input('application_number')) ? $request->input('application_number') : '')
            )->response($tooMany),
            Limit::perMinute(60)->by($request->ip())->response($tooMany),
        ]);

        RateLimiter::for('message-send', fn (Request $request) => [
            Limit::perMinute(20)->by($byUserOrIp($request))->response($tooMany),
        ]);

        // Admin -> applicant email: each send is real mail to a
        // third party, so bound it tighter than in-app messages.
        RateLimiter::for('applicant-message', fn (Request $request) => [
            Limit::perMinute(10)->by($byUserOrIp($request))->response($tooMany),
        ]);

        // Officer/student account provisioning + setup-email resend.
        RateLimiter::for('account-provision', fn (Request $request) => [
            Limit::perMinute(10)->by($byUserOrIp($request))->response($tooMany),
        ]);
    }
}
