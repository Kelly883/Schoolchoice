<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Receipt extends Model
{
    use HasFactory;

    protected $fillable = [
        'payment_id',
        'receipt_number',
        'amount',
        'issued_at',
        'downloaded_at',
        'file_path',
        'voided_at',
        'void_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'issued_at' => 'datetime',
        'downloaded_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    /**
     * A receipt is voided when its payment is refunded in full. Partial
     * refunds leave it valid (surfaced as a note in the presenter).
     */
    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /**
     * Get the payment.
     */
    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }
}
