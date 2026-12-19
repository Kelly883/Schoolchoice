<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Refund extends Model
{
    use HasFactory;

    public const STATUS_REQUESTED = 'requested';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_REQUESTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_PROCESSING,
        self::STATUS_PROCESSED,
        self::STATUS_FAILED,
    ];

    /**
     * Statuses that reserve money against the payment's refundable cap.
     * Pending requests count, so duplicate/parallel requests can never
     * over-claim; rejected/failed release their reservation.
     */
    public const RESERVED_STATUSES = [
        self::STATUS_REQUESTED,
        self::STATUS_APPROVED,
        self::STATUS_PROCESSING,
        self::STATUS_PROCESSED,
    ];

    protected $fillable = [
        'payment_id',
        'invoice_id',
        'requested_by',
        'amount',
        'currency',
        'reason',
        'status',
        'gateway',
        'gateway_refund_reference',
        'gateway_response',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'processed_at',
        'failure_reason',
        'attempts',
        'idempotency_key',
        'gateway_amount',
        'gateway_processed_confirmed_at',
        'resolution',
        'credited_amount',
        'claim_token',
        'claim_claimed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'processed_at' => 'datetime',
        'gateway_response' => 'array',
        'attempts' => 'integer',
        'gateway_amount' => 'decimal:2',
        'gateway_processed_confirmed_at' => 'datetime',
        'credited_amount' => 'decimal:2',
        'claim_claimed_at' => 'datetime',
    ];

    /**
     * Raw gateway payloads and the client's idempotency key are internal
     * bookkeeping; never serialize them back to API clients.
     */
    protected $hidden = [
        'gateway_response',
        'idempotency_key',
        'claim_token',
    ];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    /** Per-entry gateway refund ledger rows for this refund. */
    public function gatewayEntries()
    {
        return $this->hasMany(GatewayRefundEntry::class)->orderBy('id');
    }

    /**
     * Ledger discrepancy: a processed entry whose accounted part does
     * not equal its gateway figure and which no admin resolution has
     * closed (correction, duplicate, or a net-zero composition of
     * both). Null when the ledger has no rows (legacy scalar state).
     */
    public function hasLedgerProcessedDiscrepancy(): bool
    {
        if (!\App\Features\Payments\Services\GatewayRefundLedger::tableExists()) {
            return false;
        }

        return $this->gatewayEntries()
            ->where('status', GatewayRefundEntry::STATUS_PROCESSED)
            ->where(fn ($q) => $q->whereNull('resolution')
                ->orWhere('resolution', '!=', 'dismissed'))
            ->get()
            ->contains(fn (GatewayRefundEntry $e) => $e->accountedKobo() !== $e->amountKobo());
    }

    public function hasLedgerOriginalProcessed(): bool
    {
        if (!\App\Features\Payments\Services\GatewayRefundLedger::tableExists()) {
            return false;
        }

        return $this->gatewayEntries()
            ->where('status', GatewayRefundEntry::STATUS_PROCESSED)
            ->whereIn('kind', [GatewayRefundEntry::KIND_ORIGINAL, GatewayRefundEntry::KIND_MANUAL])
            ->get()
            ->contains(fn (GatewayRefundEntry $e) => !$e->isDismissed()
                || $e->accountedKobo() > 0);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function scopeStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    /** Refunds reserving money against a payment's refundable cap. */
    public function scopeReservedForPayment(Builder $query, int $paymentId): Builder
    {
        return $query->where('payment_id', $paymentId)
            ->whereIn('status', self::RESERVED_STATUSES);
    }

    /** Gateway-reported amount differs from the requested amount. */
    public function hasAmountMismatch(): bool
    {
        if ($this->gateway_amount !== null
            && (int) round(((float) $this->gateway_amount) * 100)
                !== (int) round(((float) $this->amount) * 100)) {
            return true;
        }

        return $this->hasLedgerProcessedDiscrepancy();
    }

    /**
     * Stored proof the gateway actually PROCESSED this refund (money
     * left), as opposed to a pending/processing signal: the explicit
     * confirmation timestamp recorded by RefundService, or — for rows
     * parked before that column existed — a stored gateway response
     * whose status is a processed terminal state. A pending signal
     * never counts, so it can never settle a mismatch.
     */
    public function hasProcessedConfirmation(): bool
    {
        if ($this->gateway_processed_confirmed_at !== null) {
            return true;
        }
        if ($this->hasLedgerOriginalProcessed()) {
            return true;
        }
        $status = strtolower((string) ($this->gateway_response['status'] ?? ''));

        return in_array($status, ['processed', 'completed', 'success', 'successful'], true);
    }

    /**
     * Parked amount mismatch: the gateway PROCESSED a refund for a
     * different amount than requested (processed confirmation stored)
     * and no admin resolution has been recorded. Money has left, so
     * the refund stays in processing/approved with its cap reserved at
     * the gateway amount; a late pending/failed signal must never
     * mutate it, flip it to failed, or release the cap. Only an
     * authoritative processed correction (re-park) or admin
     * resolveMismatch() moves it. (Failed is included so a legacy row
     * that reached failed with an unresolved mismatch can still be
     * resolved, not re-issued. A confirmed gateway_amount equal to
     * the requested amount is also parked: that only happens when a
     * processed correction superseded an earlier parked amount, and
     * an admin must still accept the corrected figure.)
     */
    public function isParkedMismatch(): bool
    {
        // Ledger form: the original entry has processed (money left)
        // but the refund has not settled and no admin resolution
        // stands — parked for accept/mark-failed, whatever the
        // derived scalar currently restates.
        if ($this->resolution === null
            && in_array($this->status, [self::STATUS_PROCESSING, self::STATUS_APPROVED, self::STATUS_FAILED], true)
            && $this->hasLedgerOriginalProcessed()) {
            return true;
        }

        return $this->gateway_amount !== null
            && $this->resolution === null
            && in_array($this->status, [self::STATUS_PROCESSING, self::STATUS_APPROVED, self::STATUS_FAILED], true)
            && $this->hasProcessedConfirmation()
            && ($this->hasAmountMismatch() || $this->gateway_processed_confirmed_at !== null);
    }

    /**
     * Pending amount mismatch: the gateway signalled a different
     * amount but has NOT confirmed processing. This is not parked and
     * cannot be accepted/settled; it stays processing (cap reserved
     * at the larger figure) until a processed/failed signal lands.
     * gateway_amount holds the MAXIMUM pending amount seen: a later
     * pending signal can raise the reservation, never lower it.
     */
    public function isPendingMismatch(): bool
    {
        return $this->hasAmountMismatch()
            && $this->resolution === null
            && in_array($this->status, [self::STATUS_PROCESSING, self::STATUS_APPROVED], true)
            && !$this->hasProcessedConfirmation();
    }

    /**
     * Post-settlement correction: this refund already settled as
     * processed (accounting applied at `amount`), then the gateway
     * reported a different processed total for it — a corrected
     * amount on the same gateway refund, or an additional duplicate
     * gateway refund — stored in gateway_amount with resolution
     * cleared. Accounted money no longer equals gateway truth, so
     * the correction is flagged (PaymentReconciliation), reserves
     * the larger figure, blocks further refunds on the payment, and
     * waits for an admin to accept the gateway total (accounting
     * adjusts by the delta) or dismiss it with proof. It is never
     * silently dropped.
     */
    public function isPostSettlementCorrection(): bool
    {
        if ($this->status === self::STATUS_PROCESSED
            && $this->resolution === null
            && $this->hasLedgerProcessedDiscrepancy()) {
            return true;
        }

        return $this->status === self::STATUS_PROCESSED
            && $this->gateway_amount !== null
            && $this->resolution === null
            && $this->hasAmountMismatch()
            && $this->hasProcessedConfirmation();
    }

    /** Any unresolved gateway-amount state an admin must resolve. */
    public function hasUnresolvedGatewayAmount(): bool
    {
        return $this->isParkedMismatch()
            || $this->isPendingMismatch()
            || $this->isPostSettlementCorrection();
    }

    /**
     * Kobo this refund reserves against the payment's refundable cap:
     * the requested/accounted amount, or the gateway-reported amount
     * when that is larger and unresolved (pending max, parked, or
     * post-settlement correction) — money may leave (or has left) at
     * the gateway figure, so other refunds must not claim it. A
     * downward correction still reserves the accounted amount until
     * an admin resolves it.
     */
    public function effectiveReservedKobo(): int
    {
        if (!in_array($this->status, self::RESERVED_STATUSES, true)) {
            return 0;
        }
        $amountKobo = (int) round(((float) $this->amount) * 100);
        if (\App\Features\Payments\Services\GatewayRefundLedger::tableExists()
            && $this->gatewayEntries()->exists()) {
            return app(\App\Features\Payments\Services\GatewayRefundLedger::class)
                ->refundReservedKobo($this);
        }
        if ($this->gateway_amount !== null && $this->resolution === null) {
            return max($amountKobo, (int) round(((float) $this->gateway_amount) * 100));
        }

        return $amountKobo;
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_PROCESSED, self::STATUS_REJECTED], true);
    }
}
