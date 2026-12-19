<?php

namespace App\Features\Payments\Services;

use App\Models\FeeStructure;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\GatewayRefundEntry;
use App\Models\Refund;
use App\Models\Student;

/**
 * Consistent API serialization for the fees/payments surface.
 * Money is always a decimal string ("50000.00"); dates are ISO strings.
 */
class PaymentPresenter
{
    public static function student(?Student $student): ?array
    {
        if (!$student) {
            return null;
        }

        $data = [
            'id' => $student->id,
            'admission_number' => $student->admission_number,
            'first_name' => $student->first_name,
            'last_name' => $student->last_name,
            'name' => trim($student->first_name . ' ' . $student->last_name),
            'class_id' => $student->class_id,
            'parent_id' => $student->parent_id,
            'status' => $student->status,
        ];

        if ($student->relationLoaded('class')) {
            $class = $student->getRelation('class');
            $data['class'] = $class ? [
                'id' => $class->id,
                'name' => $class->name,
                'section' => $class->section,
            ] : null;
        }

        return $data;
    }

    public static function feeStructure(FeeStructure $fee): array
    {
        $data = [
            'id' => $fee->id,
            'class_id' => $fee->class_id,
            'academic_session_id' => $fee->academic_session_id,
            'name' => $fee->name,
            'amount' => self::money($fee->amount),
            'due_date' => $fee->due_date?->format('Y-m-d'),
            'description' => $fee->description,
            'is_recurring' => (bool) $fee->is_recurring,
            'created_at' => $fee->created_at?->toIso8601String(),
            'updated_at' => $fee->updated_at?->toIso8601String(),
        ];

        if (isset($fee->invoices_count)) {
            $data['invoices_count'] = (int) $fee->invoices_count;
        }

        return $data;
    }

    public static function invoice(Invoice $invoice): array
    {
        $data = [
            'id' => $invoice->id,
            'student_id' => $invoice->student_id,
            'application_id' => $invoice->application_id ?? null,
            'kind' => $invoice->kind ?? 'school_fee',
            'description' => $invoice->description ?? null,
            'fee_structure_id' => $invoice->fee_structure_id,
            'amount' => self::money($invoice->amount),
            'paid_amount' => self::money($invoice->paid_amount ?? 0),
            'balance' => $invoice->balance,
            'due_date' => $invoice->due_date?->format('Y-m-d'),
            'status' => $invoice->status,
            'generated_at' => $invoice->generated_at?->toIso8601String(),
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'created_at' => $invoice->created_at?->toIso8601String(),
            'updated_at' => $invoice->updated_at?->toIso8601String(),
        ];

        if ($invoice->relationLoaded('student')) {
            $data['student'] = self::student($invoice->student);
        }

        if ($invoice->relationLoaded('feeStructure')) {
            $data['fee_structure'] = $invoice->feeStructure
                ? self::feeStructure($invoice->feeStructure)
                : null;
        }

        return $data;
    }

    public static function payment(Payment $payment): array
    {
        $metadata = $payment->metadata ?? [];

        $data = [
            'id' => $payment->id,
            'user_id' => $payment->user_id,
            'invoice_id' => $payment->invoice_id,
            'amount' => self::money($payment->amount),
            'currency' => $payment->currency,
            'gateway' => $payment->gateway,
            'gateway_reference' => $payment->gateway_reference,
            'reference' => $payment->gateway_reference,
            'status' => $payment->status,
            'authorization_url' => $metadata['authorization_url'] ?? null,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'verified_at' => $payment->verified_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
            'updated_at' => $payment->updated_at?->toIso8601String(),
            // Refund progress. `status` stays `successful` after a
            // refund; refund_state is null | partially_refunded | refunded.
            'refunded_amount' => self::money($payment->refunded_amount ?? 0),
            'refund_state' => $payment->refundState(),
            // Over-credit / reconciliation visibility for admins:
            // overpayment_amount > 0 means excess money was taken and
            // an automatic refund request exists for it.
            'overpayment_amount' => self::money($payment->overpayment_amount ?? 0),
            // Portion applied to the invoice; amount - credited is the
            // excess. Null = not recorded yet (pending/failed).
            'credited_amount' => $payment->credited_amount === null
                ? null
                : self::money($payment->credited_amount),
            'reconciliation_flag' => $payment->reconciliation_flag,
            'flagged' => (bool) (($payment->metadata['flagged'] ?? false)
                || $payment->reconciliation_flag),
        ];

        if ($payment->relationLoaded('refunds')) {
            // Exact refundable balance: pending requests reserve money,
            // so this is amount minus requested/approved/processing/
            // processed refunds. Only computed when refunds are loaded
            // to avoid N+1 queries in list endpoints.
            // Ledger reservation (per-entry sums plus unmatched
            // entries), matching RefundService's refundable cap.
            $reservedKobo = app(GatewayRefundLedger::class)
                ->paymentReservedKobo($payment);
            $data['reserved_refund_amount'] = PaymentService::naira((int) $reservedKobo);
            $data['refundable_amount'] = PaymentService::naira(
                max(0, PaymentService::kobo($payment->amount) - (int) $reservedKobo)
            );
        }

        if ($payment->relationLoaded('invoice')) {
            $data['invoice'] = $payment->invoice ? self::invoice($payment->invoice) : null;
        }

        return $data;
    }

    public static function refund(Refund $refund): array
    {
        $data = [
            'id' => $refund->id,
            'payment_id' => $refund->payment_id,
            'invoice_id' => $refund->invoice_id,
            'requested_by' => $refund->requested_by,
            'amount' => self::money($refund->amount),
            'currency' => $refund->currency,
            'reason' => $refund->reason,
            // requested | approved | rejected | processing | processed | failed.
            // `processing` means the gateway accepted the refund but has
            // not confirmed it — it is NOT yet refunded money.
            'status' => $refund->status,
            'gateway' => $refund->gateway,
            'gateway_refund_reference' => $refund->gateway_refund_reference,
            'approved_by' => $refund->approved_by,
            'approved_at' => $refund->approved_at?->toIso8601String(),
            'rejected_by' => $refund->rejected_by,
            'rejected_at' => $refund->rejected_at?->toIso8601String(),
            'rejection_reason' => $refund->rejection_reason,
            'processed_at' => $refund->processed_at?->toIso8601String(),
            'failure_reason' => $refund->failure_reason,
            'attempts' => (int) $refund->attempts,
            // Amount-mismatch parking: gateway_amount is what the
            // gateway reported refunding (for a pending mismatch, the
            // maximum pending amount seen; for a post-settlement
            // correction, the gateway's corrected/duplicate total);
            // resolution records how an admin settled the mismatch
            // (null = unresolved). amount_mismatch = PARKED or
            // post-settlement correction (processed-confirmed, admin
            // may accept the gateway amount); pending_amount_mismatch
            // = gateway signalled a different amount but has not
            // confirmed processing (cannot be accepted/settled yet).
            'gateway_amount' => $refund->gateway_amount === null
                ? null
                : self::money($refund->gateway_amount),
            'amount_mismatch' => $refund->isParkedMismatch()
                || $refund->isPostSettlementCorrection(),
            'pending_amount_mismatch' => $refund->isPendingMismatch(),
            'post_settlement_correction' => $refund->isPostSettlementCorrection(),
            // A live issuance claim means a gateway POST may be in
            // flight right now: manual resolution is blocked until
            // it settles or goes stale (claim token itself is hidden).
            'issuance_claim_active' => $refund->claim_token !== null
                && $refund->claim_claimed_at !== null
                && $refund->claim_claimed_at->gte(now()->subMinutes(10)),
            'gateway_processed_confirmed_at' => $refund->gateway_processed_confirmed_at?->toIso8601String(),
            'resolution' => $refund->resolution,
            // Portion of this refund that decremented the invoice
            // (excess is refunded first). Null until processed.
            'credited_amount' => $refund->credited_amount === null
                ? null
                : self::money($refund->credited_amount),
            // Per-entry gateway ledger: gateway_amount above is the
            // derived processed total; these sums and entries show
            // its composition (original, corrections, duplicates,
            // pending duplicates) and what is accounted vs reserved.
            'gateway_processed_total' => null,
            'gateway_pending_total' => null,
            'gateway_accounted_total' => null,
            'gateway_reserved_total' => null,
            'gateway_entries' => [],
            'created_at' => $refund->created_at?->toIso8601String(),
            'updated_at' => $refund->updated_at?->toIso8601String(),
        ];

        if (GatewayRefundLedger::tableExists()) {
            $ledger = app(GatewayRefundLedger::class);
            $totals = $ledger->totals($refund);
            if ($totals['entries']->isNotEmpty()) {
                $data['gateway_processed_total'] = PaymentService::naira($totals['processed']);
                $data['gateway_pending_total'] = PaymentService::naira($totals['pending_reserved']);
                $data['gateway_accounted_total'] = PaymentService::naira($totals['accounted']);
                $data['gateway_reserved_total'] = PaymentService::naira(
                    $ledger->refundReservedKobo($refund)
                );
                $data['gateway_entries'] = $totals['entries']
                    ->map(fn (GatewayRefundEntry $entry) => [
                        'id' => $entry->id,
                        'gateway_entry_id' => $entry->gateway_entry_id,
                        'kind' => $entry->kind,
                        'status' => $entry->status,
                        'amount' => self::money($entry->amount),
                        'max_pending_amount' => self::money($entry->max_pending_amount),
                        'accounted_amount' => self::money($entry->accounted_amount),
                        'reserved_amount' => PaymentService::naira($entry->reservedKobo()),
                        'source' => $entry->source,
                        'resolution' => $entry->resolution,
                        'first_seen_at' => $entry->first_seen_at?->toIso8601String(),
                        'last_seen_at' => $entry->last_seen_at?->toIso8601String(),
                    ])->all();
            }
        }

        if ($refund->relationLoaded('payment')) {
            $data['payment'] = $refund->payment ? self::payment($refund->payment) : null;
        }

        if ($refund->relationLoaded('invoice')) {
            $data['invoice'] = $refund->invoice ? self::invoice($refund->invoice) : null;
        }

        if ($refund->relationLoaded('requestedBy')) {
            $requester = $refund->requestedBy;
            $data['requested_by_user'] = $requester ? [
                'id' => $requester->id,
                'name' => $requester->name,
                'email' => $requester->email,
                'role' => $requester->role,
            ] : null;
        }

        return $data;
    }

    public static function receipt(Receipt $receipt): array
    {
        $data = [
            'id' => $receipt->id,
            'payment_id' => $receipt->payment_id,
            'receipt_number' => $receipt->receipt_number,
            'amount' => self::money($receipt->amount),
            'issued_at' => $receipt->issued_at?->toIso8601String(),
            'created_at' => $receipt->created_at?->toIso8601String(),
            'updated_at' => $receipt->updated_at?->toIso8601String(),
            // Set when the payment was refunded in full.
            'voided_at' => $receipt->voided_at?->toIso8601String(),
            'void_reason' => $receipt->void_reason,
            'refund_note' => null,
        ];

        if ($receipt->relationLoaded('payment') && $receipt->payment) {
            $payment = $receipt->payment;
            $data['payment'] = [
                'id' => $payment->id,
                'gateway' => $payment->gateway,
                'gateway_reference' => $payment->gateway_reference,
                'reference' => $payment->gateway_reference,
                'status' => $payment->status,
                'invoice_id' => $payment->invoice_id,
                'refunded_amount' => self::money($payment->refunded_amount ?? 0),
                'refund_state' => $payment->refundState(),
            ];

            // Partial refund: receipt stays valid, annotated with what
            // was returned. Full refund voids it (voided_at above).
            if (!$receipt->isVoided() && $payment->refundState() === 'partially_refunded') {
                $data['refund_note'] = 'Partially refunded: NGN '
                    . self::money($payment->refunded_amount ?? 0)
                    . ' of NGN ' . self::money($payment->amount) . ' returned.';
            }

            if ($payment->relationLoaded('invoice')) {
                $data['invoice'] = $payment->invoice ? self::invoice($payment->invoice) : null;
            }
        }

        return $data;
    }

    public static function money(mixed $value): string
    {
        return number_format((float) ($value ?? 0), 2, '.', '');
    }
}
