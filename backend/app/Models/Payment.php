<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'invoice_id',
        'amount',
        'currency',
        'gateway',
        'gateway_reference',
        'gateway_response',
        'status',
        'paid_at',
        'verified_at',
        'verified_by',
        'metadata',
        'idempotency_key',
        'refunded_amount',
        'overpayment_amount',
        'reconciliation_flag',
        'previous_gateway_references',
        'credited_amount',
        'reservation_refreshed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'verified_at' => 'datetime',
        'gateway_response' => 'array',
        'metadata' => 'array',
        'overpayment_amount' => 'decimal:2',
        'previous_gateway_references' => 'array',
        'credited_amount' => 'decimal:2',
        'reservation_refreshed_at' => 'datetime',
    ];

    /**
     * Raw gateway payloads and the client's idempotency key are internal
     * bookkeeping; never serialize them back to API clients.
     */
    protected $hidden = [
        'gateway_response',
        'idempotency_key',
    ];

    /**
     * Get the user who made the payment.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the invoice.
     */
    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Get the receipt.
     */
    public function receipt()
    {
        return $this->hasOne(Receipt::class);
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * Portion of this payment actually applied to the invoice, in kobo.
     * credited_amount is recorded by reconcile() (and backfilled by
     * migration 000090); null means unrecorded (pending/failed, or a
     * legacy/direct row), in which case everything except the recorded
     * overpayment is treated as credited. amount - credited = excess.
     */
    public function creditedKobo(): int
    {
        $amountKobo = (int) round(((float) $this->amount) * 100);
        if ($this->credited_amount !== null) {
            return max(0, min($amountKobo, (int) round(((float) $this->credited_amount) * 100)));
        }

        return max(0, $amountKobo - (int) round(((float) ($this->overpayment_amount ?? 0)) * 100));
    }

    /** Excess taken beyond the invoice balance, in kobo. */
    public function excessKobo(): int
    {
        return max(0, (int) round(((float) $this->amount) * 100) - $this->creditedKobo());
    }

    /**
     * Derived refund state. `status` deliberately stays `successful`
     * after a refund (the charge did happen; reconciliation treats it
     * as terminal) — refund progress lives in refunded_amount.
     *
     * @return 'refunded'|'partially_refunded'|null
     */
    public function refundState(): ?string
    {
        $amountKobo = (int) round(((float) $this->amount) * 100);
        $refundedKobo = (int) round(((float) ($this->refunded_amount ?? 0)) * 100);

        if ($refundedKobo <= 0) {
            return null;
        }

        return $amountKobo > 0 && $refundedKobo >= $amountKobo
            ? 'refunded'
            : 'partially_refunded';
    }
}
