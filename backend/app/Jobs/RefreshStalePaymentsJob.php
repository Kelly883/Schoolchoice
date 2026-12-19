<?php

namespace App\Jobs;

use App\Features\Payments\Services\PaymentService;
use App\Models\Payment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Re-verify stale pending payments against the gateways (missed
 * webhooks). Dispatched by the scheduler (routes/console.php) onto
 * the default queue so it runs on the WORKER, which holds the gateway
 * secrets; the scheduler process deliberately has none and must never
 * call the gateway itself.
 *
 * Rotation (sweep-starvation fix, mirroring RefreshStaleRefundsJob):
 * PaymentService::refreshStalePending() takes the oldest stale
 * payments after an id cursor, so this job persists that cursor in
 * the cache and advances it past the whole batch every sweep —
 * 50 persistently failing/still-pending payments can no longer
 * occupy every sweep and starve newer stale payments. Each sweep
 * takes the next batch (id > cursor, oldest first), wrapping to the
 * beginning when the end is reached, so every stale payment is
 * reached within ceil(backlog/batch) sweeps. Failures are retried
 * on the next wrap. The cursor expires after 30 days without a
 * sweep (or on cache flush), which only resets rotation to the
 * oldest batch for one sweep.
 *
 * PaymentService logs and swallows per-payment gateway failures and
 * excludes gateways without a configured secret from selection, so
 * a job failure here means something structural (DB/cache down) and
 * a bounded retry with backoff is safe: the sweep is idempotent
 * (reconciliation is exactly-once in the service). If the cursor
 * write fails after a batch, the next sweep simply rechecks that
 * batch — duplicate refresh is harmless.
 */
class RefreshStalePaymentsJob implements ShouldQueue
{
    use Queueable;

    /** Payments refreshed per sweep (same batch size as the service sweep). */
    public const BATCH_SIZE = 50;

    /** Cache key holding the last payment id included in a sweep. */
    public const CURSOR_KEY = 'sweep:refresh-stale-payments:cursor';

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

    public function handle(PaymentService $payments): void
    {
        [$afterId, $batchLastId] = $this->nextBatchCursor();

        $checked = $payments->refreshStalePending($this->batchSize, $afterId);

        if ($batchLastId !== null) {
            // Advance past the whole batch (failures included) so
            // persistent failures rotate to the back of the queue.
            Cache::put(
                self::CURSOR_KEY,
                $batchLastId,
                now()->addDays(30),
            );
        }

        Log::info('Stale payment refresh sweep finished', [
            'checked' => $checked,
            'after_id' => $afterId,
            'cursor' => $batchLastId,
        ]);
    }

    /**
     * Rotation cursor for this sweep: [afterId to pass to the
     * service, last payment id in the batch the service will take].
     * Selection mirrors PaymentService::refreshStalePending()
     * (pending, 30 minutes to 7 days old, configured-secret gateway,
     * oldest first). When no stale payment sits beyond the cursor,
     * wrap to the beginning. A short final batch is NOT topped up
     * from the beginning — one short sweep per cycle is the cheaper
     * price for a strict no-repeat rotation.
     *
     * @return array{0: int, 1: ?int}
     */
    private function nextBatchCursor(): array
    {
        $gateways = array_values(array_filter(
            ['paystack', 'flutterwave'],
            fn (string $gateway) => (bool) config("services.{$gateway}.secret_key"),
        ));
        if ($gateways === []) {
            return [0, null];
        }

        $cursor = (int) Cache::get(self::CURSOR_KEY, 0);

        $query = fn () => Payment::where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes(30))
            ->where('created_at', '>=', now()->subDays(7))
            ->whereIn('gateway', $gateways)
            ->orderBy('id');

        $batchIds = $query()
            ->where('id', '>', $cursor)
            ->limit($this->batchSize)
            ->pluck('id')
            ->all();

        if ($batchIds === [] && $cursor > 0) {
            $batchIds = $query()
                ->limit($this->batchSize)
                ->pluck('id')
                ->all();

            return [0, $batchIds === [] ? null : (int) end($batchIds)];
        }

        return [$cursor, $batchIds === [] ? null : (int) end($batchIds)];
    }
}
