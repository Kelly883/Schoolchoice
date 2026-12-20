<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Delivers one redacted error payload to the monitoring webhook.
 *
 * The webhook URL and secret are read from config at run time, never
 * serialized into the job payload (the queue store must not become a
 * secret store). 5xx/429/connection failures retry with backoff;
 * other 4xx are logged and dropped (receiver misconfiguration will
 * not fix itself by retrying).
 */
class SendMonitoringWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300];

    public int $timeout = 15;

    /** @param array<string, mixed> $payload redacted error payload */
    public function __construct(private array $payload)
    {
    }

    public function handle(): void
    {
        $url = config('monitoring.webhook_url');
        if (!config('monitoring.enabled') || !is_string($url) || trim($url) === '') {
            return;
        }

        $body = json_encode($this->payload, JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return;
        }

        $headers = [
            'Content-Type' => 'application/json',
            'X-Monitoring-Event' => (string) ($this->payload['event'] ?? 'server_error'),
        ];

        $secret = config('monitoring.webhook_secret');
        if (is_string($secret) && $secret !== '') {
            $timestamp = (string) time();
            $headers['X-Monitoring-Timestamp'] = $timestamp;
            $headers['X-Monitoring-Signature'] = 'sha256='
                . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        }

        try {
            $response = Http::timeout(max(1, (int) config('monitoring.timeout_seconds', 5)))
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (ConnectionException $e) {
            // Retryable: receiver/network temporarily unavailable.
            throw $e;
        }

        if ($response->status() === 429 || $response->serverError()) {
            throw new \RuntimeException(
                'Monitoring webhook returned HTTP ' . $response->status()
            );
        }

        if ($response->failed()) {
            Log::warning('Monitoring webhook rejected payload', [
                'status' => $response->status(),
                'event' => $this->payload['event'] ?? null,
            ]);
        }
    }
}
