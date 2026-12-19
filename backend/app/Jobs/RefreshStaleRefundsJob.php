<?php

namespace App\Jobs;

use App\Features\Payments\Services\RefundService;
use App\Models\Refund;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Refresh in-flight refunds (approved/processing) whose gateway
 * outcome is unconfirmed. Dispatched by the scheduler
 * (routes/console.php) onto the default queue so it runs on the
 * WORKER, which holds the gateway secrets; the scheduler process
 * deliberately has none and must never call the gateway itself.
 *
 * Rotation (sweep-starvation fix): RefundService::refreshStale()
 * always takes the 50 OLDEST stale refunds, so 50 persistently
 * failing/unconfirmable refunds (gateway error, no refund id,
 * proof-of-absence blocked, ...) occupied every sweep forever and
 * newer refunds were never refreshed. This job therefore does its
 * own selection and calls the service's public per-refund
 * refresh(null, $refund) — the exact call refreshStale() makes —
 * over a rotating id cursor persisted in the cache:
 *
 *  - each sweep takes the next batch (id > cursor, oldest first),
 *    wrapping to the beginning when the end is reached, so every
 *    stale refund is reached within ceil(backlog/batch) sweeps
 *    however many persistent failures sit at the front;
 *  - the cursor advances past the whole batch even when every
 *    refresh in it fails — failures are retried on the next wrap,
 *    never allowed to block newer refunds;
 *  - refunds for gateways without a configured secret are excluded
 *    from selection (refresh would no-op on them) so they cannot
 *    consume batch slots; when the secret is configured they join
 *    the rotation at their id position;
 *  - there is no age expiry for refunds (unlike payments' 7-day
 *    window): an approved/processing refund is money-out in flight
 *    until it reaches a terminal state, so it stays in rotation
 *    until then. The cursor itself expires after 30 days without a
 *    sweep (or on cache flush), which only resets rotation to the
 *    oldest batch — the pre-fix behaviour for one sweep.
 *
 * Per-refund failures are logged and swallowed, mirroring
 * refreshStale(); a job-level failure means something structural
 * (DB/cache down) and a bounded retry with backoff is safe: refresh
 * is idempotent (exactly-once accounting in the service). If the
 * cursor write fails after a batch, the next sweep simply rechecks
 * that batch — duplicate refresh is harmless.
 */
class RefreshStaleRefundsJob implements ShouldQueue
{
    use Queueable;

    /** Refunds refreshed per sweep (same batch size as the service sweep). */
    public const BATCH_SIZE = 50;

    /** Cache key holding the last refund id included in a sweep. */
    public const CURSOR_KEY = 'sweep:refresh-stale-refunds:cursor';

    /** Bounded retries; the next scheduled sweep is the real backstop. */
    public int $tries = 3;

    /** Seconds between retries. */
    public array $backoff = [60, 300, 900];

    /**
     * Must stay below the worker --timeout (180s in compose/render)
     * and well below queue retry_after (240s, config/queue.php), so a
     * slow sweep is killed/retried by the worker before the queue
     * redelivers it to another worker concurrently.
     */
    public int $timeout = 170;

    public function __construct(
        public int $batchSize = self::BATCH_SIZE,
    ) {
        // Explicit: the worker runs --queue=default (compose/render).
        $this->onQueue('default');
        $this->batchSize = max(1, $batchSize);
    }

    public function handle(RefundService $refunds): void
    {
        $batch = $this->nextBatch();

        $checked = 0;
        foreach ($batch as $refund) {
            try {
                $refunds->refresh(null, $refund);
                $checked++;
            } catch (\Throwable $e) {
                Log::warning('Stale refund refresh failed', [
                    'refund_id' => $refund->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($batch !== []) {
            // Advance past the whole batch (failures included) so
            // persistent failures rotate to the back of the queue.
            Cache::put(
                self::CURSOR_KEY,
                (int) end($batch)->id,
                now()->addDays(30),
            );
        }

        Log::info('Stale refund refresh sweep finished', [
            'checked' => $checked,
            'batch' => count($batch),
        ]);
    }

    /**
     * Next rotating batch of stale in-flight refunds: id > cursor
     * first (oldest first), then wrap to the beginning to fill the
     * batch. Selection mirrors RefundService::refreshStale()
     * (approved/processing, untouched for 30+ minutes) plus the
     * configured-secret filter the service applies per refund.
     *
     * @return list<Refund>
     */
    private function nextBatch(): array
    {
        $gateways = array_values(array_filter(
            ['paystack', 'flutterwave'],
            fn (string $gateway) => (bool) config("services.{$gateway}.secret_key"),
        ));
        if ($gateways === []) {
            return [];
        }

        $cursor = (int) Cache::get(self::CURSOR_KEY, 0);

        $query = fn () => Refund::whereIn('status', [Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING])
            ->where('updated_at', '<', now()->subMinutes(30))
            ->whereIn('gateway', $gateways)
            ->orderBy('id');

        $batch = $query()
            ->where('id', '>', $cursor)
            ->limit($this->batchSize)
            ->get()
            ->all();

        if ($batch === [] && $cursor > 0) {
            // End of the rotation reached: wrap to the oldest batch.
            // (A short final batch is NOT topped up from the
            // beginning — that would repeat refunds and skew the
            // cursor; one short sweep per cycle is the cheaper
            // price for a strict no-repeat rotation.)
            $batch = $query()
                ->limit($this->batchSize)
                ->get()
                ->all();
        }

        return $batch;
    }
}
