<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Flagged record for a signed gateway success that could not be
 * credited to a payment (unknown reference, or the payment is in a
 * terminal failed state). Money may have moved: an admin resolves
 * these via POST /admin/payment-reconciliations/{id}/resolve
 * (credit | refund | dismiss). Status: flagged ->
 * resolved_credit | resolved_refund | resolved_dismissed.
 */
class PaymentReconciliation extends Model
{
    protected $fillable = [
        'gateway',
        'gateway_reference',
        'payment_id',
        'amount',
        'currency',
        'status',
        'reason',
        'payload',
        'payer_email',
        'resolved_by',
        'resolved_at',
        'resolution_reason',
        'refund_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payload' => 'array',
        'resolved_at' => 'datetime',
    ];

    protected $hidden = ['payload'];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function refund()
    {
        return $this->belongsTo(Refund::class);
    }

    public function resolvedBy()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isResolved(): bool
    {
        return $this->status !== 'flagged';
    }
}
