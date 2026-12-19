<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'application_id',
        'kind',
        'description',
        'fee_structure_id',
        'amount',
        'due_date',
        'status',
        'generated_at',
        'paid_at',
        'paid_amount',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'due_date' => 'date',
        'generated_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    protected $appends = [
        'balance',
    ];

    /**
     * Outstanding balance in kobo (integer minor units; never floats).
     */
    public function balanceKobo(): int
    {
        $amount = (int) round(((float) $this->amount) * 100);
        $paid = (int) round(((float) ($this->paid_amount ?? 0)) * 100);

        return max(0, $amount - $paid);
    }

    /**
     * Outstanding balance as a decimal string, e.g. "12500.00".
     */
    public function getBalanceAttribute(): string
    {
        return number_format($this->balanceKobo() / 100, 2, '.', '');
    }

    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * Get the student.
     */
    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * Get the fee structure.
     */
    public function feeStructure()
    {
        return $this->belongsTo(FeeStructure::class);
    }
}
