<?php

namespace App\Features\Monitoring\Services;

use App\Jobs\SendMonitoringWebhookJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Config-gated error reporting to an operator webhook.
 *
 * - Off unless config/monitoring.php `enabled` is true AND a webhook
 *   URL is set; otherwise report() is a no-op.
 * - Payloads are redacted: secret/PII keys are replaced, emails and
 *   bearer tokens are scrubbed from free text, strings are capped.
 * - Identical fingerprints are forwarded at most once per dedupe
 *   window (cache), so an error storm cannot flood the receiver or
 *   the queue.
 * - Delivery is a queued job; report() itself never throws and
 *   never blocks the request on the network.
 */
class ErrorReporter
{
    /** Keys whose values never leave the server. */
    private const SENSITIVE_KEY_PATTERN = '/pass(word|phrase)?|secret|token|authorization|cookie|api[_-]?key|card|cvv|cvc|pin|bvn|nin|email|phone|address|dob|date[_-]?of[_-]?birth|first[_-]?name|last[_-]?name|child[_-]?name|applicant[_-]?name/i';

    public function isConfigured(): bool
    {
        return (bool) config('monitoring.enabled')
            && is_string(config('monitoring.webhook_url'))
            && trim((string) config('monitoring.webhook_url')) !== '';
    }

    /**
     * Report a server-side throwable. $context may carry request
     * facts (method, path, status, user_id); it is redacted here.
     */
    public function report(\Throwable $e, array $context = []): void
    {
        try {
            if (!$this->isConfigured()) {
                return;
            }

            $fingerprint = sha1(implode('|', [
                $e::class,
                $e->getFile(),
                (string) $e->getLine(),
                $this->scrub($e->getMessage()),
            ]));

            $this->dispatch('server_error', $fingerprint, [
                'exception' => $e::class,
                'message' => $this->truncate($this->scrub($e->getMessage()), 1000),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'context' => self::redact($context),
            ]);
        } catch (\Throwable $inner) {
            $this->logFailure($inner);
        }
    }

    /**
     * Report a browser client error (already validated/size-capped
     * by the endpoint). Same gating, redaction and dedupe.
     *
     * @param  array{message: string, source?: ?string, line?: ?int, column?: ?int, stack?: ?string, url?: ?string, release?: ?string}  $error
     */
    public function reportClientError(array $error, array $context = []): void
    {
        try {
            if (!$this->isConfigured()) {
                return;
            }

            $fingerprint = sha1(implode('|', [
                'client',
                $this->scrub((string) ($error['message'] ?? '')),
                (string) ($error['source'] ?? ''),
                (string) ($error['line'] ?? ''),
            ]));

            $this->dispatch('client_error', $fingerprint, [
                'message' => $this->truncate($this->scrub((string) ($error['message'] ?? '')), 1000),
                'source' => $error['source'] ?? null,
                'line' => $error['line'] ?? null,
                'column' => $error['column'] ?? null,
                'stack' => isset($error['stack'])
                    ? $this->truncate($this->scrub((string) $error['stack']), 4000)
                    : null,
                'url' => $error['url'] ?? null,
                'release' => $error['release'] ?? null,
                'context' => self::redact($context),
            ]);
        } catch (\Throwable $inner) {
            $this->logFailure($inner);
        }
    }

    private function dispatch(string $event, string $fingerprint, array $fields): void
    {
        if (!$this->claimDedupeSlot($fingerprint)) {
            return;
        }

        SendMonitoringWebhookJob::dispatch([
            'event' => $event,
            'fingerprint' => $fingerprint,
            'environment' => (string) config('app.env'),
            'app' => (string) config('app.name'),
            'version' => (string) config('app.version', 'dev'),
            'timestamp' => now()->toIso8601String(),
            ...$fields,
        ]);
    }

    /**
     * True when this fingerprint has not been forwarded inside the
     * dedupe window. Cache failures fail open (forward): dedupe is a
     * throttle, not a gate, and monitoring matters most when infra
     * is already degraded.
     */
    private function claimDedupeSlot(string $fingerprint): bool
    {
        try {
            return Cache::add(
                'monitoring:dedupe:' . $fingerprint,
                1,
                now()->addMinutes(max(1, (int) config('monitoring.dedupe_minutes', 15))),
            );
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Recursively redact an array: sensitive keys replaced, strings
     * scrubbed and capped, depth bounded.
     */
    public static function redact(array $data, int $depth = 0): array
    {
        if ($depth > 4) {
            return ['_truncated' => true];
        }

        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                $out[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $out[$key] = self::redact($value, $depth + 1);
            } elseif (is_string($value)) {
                $out[$key] = self::truncateStatic(self::scrubStatic($value), 500);
            } elseif (is_scalar($value) || $value === null) {
                $out[$key] = $value;
            } else {
                $out[$key] = '[' . get_debug_type($value) . ']';
            }
        }

        return $out;
    }

    /** Scrub emails, bearer tokens and key=value secrets from text. */
    public static function scrubStatic(string $text): string
    {
        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $text) ?? $text;
        $text = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [redacted]', $text) ?? $text;
        $text = preg_replace(
            '/\b(password|secret|token|api[_-]?key|authorization)\b\s*[:=]\s*\S+/i',
            '$1=[redacted]',
            $text,
        ) ?? $text;

        return $text;
    }

    private function scrub(string $text): string
    {
        return self::scrubStatic($text);
    }

    private function truncate(string $text, int $max): string
    {
        return self::truncateStatic($text, $max);
    }

    private static function truncateStatic(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
    }

    private function logFailure(\Throwable $e): void
    {
        try {
            Log::warning('ErrorReporter failed', ['error' => $e->getMessage()]);
        } catch (\Throwable) {
            // Reporting must never throw, even when logging is down.
        }
    }
}
