<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Error monitoring webhook (config-gated, OFF by default)
    |--------------------------------------------------------------------------
    |
    | When enabled AND a webhook URL is set, unexpected (5xx) server
    | errors — and, if separately enabled, browser client errors —
    | are POSTed as JSON to the webhook by a queued job
    | (App\Jobs\SendMonitoringWebhookJob). Payloads are redacted
    | (secrets/PII keys stripped) and deduped per fingerprint.
    |
    | If MONITORING_WEBHOOK_SECRET is set, requests carry
    |   X-Monitoring-Timestamp: <unix seconds>
    |   X-Monitoring-Signature: sha256=<HMAC-SHA256(secret, "<ts>.<body>")>
    | so the receiver can verify authenticity and reject replays.
    |
    | Nothing here is ever exposed by the health endpoint beyond
    | booleans (configured or not).
    */

    'enabled' => filter_var(env('MONITORING_ENABLED', false), FILTER_VALIDATE_BOOL),

    'webhook_url' => env('MONITORING_WEBHOOK_URL'),

    'webhook_secret' => env('MONITORING_WEBHOOK_SECRET'),

    // Browser error reporting endpoint (POST /api/v1/client-errors).
    // Independent of the webhook switch: when true the endpoint
    // accepts (throttled, size-capped) reports and logs them, and
    // forwards to the webhook too if that is configured. When false
    // the endpoint answers 404.
    'client_errors' => filter_var(env('MONITORING_CLIENT_ERRORS', false), FILTER_VALIDATE_BOOL),

    // Same error fingerprint is forwarded at most once per window.
    'dedupe_minutes' => max(1, (int) env('MONITORING_DEDUPE_MINUTES', 15)),

    'timeout_seconds' => max(1, (int) env('MONITORING_TIMEOUT_SECONDS', 5)),
];
