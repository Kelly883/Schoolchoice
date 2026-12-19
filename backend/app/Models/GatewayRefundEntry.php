<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One gateway refund entry in the per-entry ledger: the original
 * gateway refund for a local refund, a duplicate gateway entry, an
 * unmatched gateway signal, or a manual/no-id confirmation.
 *
 * Money invariants are derived from these rows (see
 * GatewayRefundLedger): reserved = processed amount, else the
 * maximum pending amount seen; accounted = the part already in local
 * accounting. A dismissed entry reserves only its accounted part
 * until a processed landing / amount change supersedes the dismissal.
 */
class GatewayRefundEntry extends Model
{
    public const KIND_ORIGINAL = 'original';
    public const KIND_DUPLICATE = 'duplicate';
    public const KIND_UNMATCHED = 'unmatched';
    public const KIND_MANUAL = 'manual';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'refund_id',
        'payment_id',
        'gateway',
        'gateway_entry_id',
        'merchant_note_refund_id',
        'kind',
        'status',
        'amount',
        'max_pending_amount',
        'accounted_amount',
        'source',
        'resolution',
        'resolved_at',
        'payload',
        'identity_evidence',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'max_pending_amount' => 'decimal:2',
        'accounted_amount' => 'decimal:2',
        'payload' => 'array',
        'identity_evidence' => 'array',
        'resolved_at' => 'datetime',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    protected $hidden = ['payload', 'identity_evidence'];

    public function refund()
    {
        return $this->belongsTo(Refund::class);
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public static function kobo(mixed $naira): int
    {
        return (int) round(((float) $naira) * 100);
    }

    public function amountKobo(): int
    {
        return self::kobo($this->amount);
    }

    public function maxPendingKobo(): int
    {
        return max(self::kobo($this->max_pending_amount), $this->amountKobo());
    }

    public function accountedKobo(): int
    {
        return self::kobo($this->accounted_amount);
    }

    /**
     * Kobo this entry reserves against its payment: the processed
     * amount once money has left, otherwise the maximum pending
     * amount seen. Failed entries reserve nothing. A dismissed entry
     * (admin proof that no (extra) money left) reserves only what is
     * already accounted, until a landing supersedes the dismissal.
     */
    public function reservedKobo(): int
    {
        if ($this->resolution === 'dismissed') {
            return $this->accountedKobo();
        }

        return match ($this->status) {
            self::STATUS_PROCESSED => $this->amountKobo(),
            self::STATUS_PENDING => $this->maxPendingKobo(),
            default => 0,
        };
    }

    public function isOriginal(): bool
    {
        return in_array($this->kind, [self::KIND_ORIGINAL, self::KIND_MANUAL], true);
    }

    public function isDismissed(): bool
    {
        return $this->resolution === 'dismissed';
    }

    /**
     * Processed money this entry contributes to adjudicated totals:
     * a dismissed entry contributes only its accounted part (admin
     * proof that the rest never left), never its full gateway
     * figure, until a change supersedes the dismissal.
     */
    public function effectiveProcessedKobo(): int
    {
        if ($this->status !== self::STATUS_PROCESSED) {
            return 0;
        }

        return $this->isDismissed() ? $this->accountedKobo() : $this->amountKobo();
    }
}
