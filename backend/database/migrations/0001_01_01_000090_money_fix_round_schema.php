<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money fix round (re-audit P1s):
 *
 *  - payments.credited_amount: the portion of a successful payment that
 *    was actually applied to its invoice (amount - credited = excess /
 *    overpayment). Nullable: null means "not recorded" (pending/failed,
 *    or a row created outside reconcile()); code treats null as
 *    amount - overpayment_amount for legacy rows.
 *    BACKFILL DESIGN for existing successful payments: per invoice,
 *    order successful payments by paid_at (nulls last) then id, and
 *    allocate each payment against the invoice TOTAL in that order —
 *    credited = min(amount, invoice total still unallocated). This
 *    mirrors reconcile()'s credit-time capping: the earliest money
 *    fills the invoice, later money is excess. Allocation is against
 *    the invoice total (not current paid_amount) because processed
 *    refunds may already have decremented paid_amount; the refund
 *    backfill below accounts for those separately. Successful payments
 *    with no invoice are credited 0 (all excess). Where the computed
 *    excess exceeds the recorded overpayment_amount, overpayment_amount
 *    is raised to the excess and reconciliation_flag is set if unset —
 *    no refund rows are auto-created by the migration (admin review).
 *  - refunds.credited_amount: the portion of a processed refund that
 *    decremented invoice.paid_amount. Refunds consume a payment's
 *    excess first; only the part beyond the excess touches the invoice.
 *    Backfilled for processed refunds in processed_at/id order using
 *    the same excess-first allocation.
 *  - refunds.claim_token / claim_claimed_at: issuance CAS claim. Only
 *    the holder of the claim token may POST a refund to the gateway.
 *  - payments.reservation_refreshed_at: pending-checkout reservation
 *    clock, refreshed on initialize retry/replay so a live checkout
 *    keeps reserving its balance.
 *  - payment_reconciliations resolution bookkeeping: payer_email
 *    captured from the gateway payload, resolved_by/at, reason, and
 *    the refund created by a `refund` resolution.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('credited_amount', 12, 2)->nullable();
            $table->timestamp('reservation_refreshed_at')->nullable();
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->decimal('credited_amount', 12, 2)->nullable();
            $table->string('claim_token')->nullable()->index();
            $table->timestamp('claim_claimed_at')->nullable();
        });

        Schema::table('payment_reconciliations', function (Blueprint $table) {
            $table->string('payer_email')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_reason')->nullable();
            $table->foreignId('refund_id')->nullable()->constrained('refunds')->nullOnDelete();
        });

        $this->backfillCreditedAmounts();
        $this->backfillRefundCreditedAmounts();

        // Pending checkouts keep reserving from their creation time
        // until a retry/replay refreshes the clock.
        DB::table('payments')
            ->where('status', 'pending')
            ->whereNull('reservation_refreshed_at')
            ->update(['reservation_refreshed_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('payment_reconciliations', function (Blueprint $table) {
            $table->dropForeign(['resolved_by']);
            $table->dropForeign(['refund_id']);
        });
        Schema::table('payment_reconciliations', function (Blueprint $table) {
            $table->dropColumn(['payer_email', 'resolved_by', 'resolved_at', 'resolution_reason', 'refund_id']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->dropIndex(['claim_token']);
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn(['credited_amount', 'claim_token', 'claim_claimed_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['credited_amount', 'reservation_refreshed_at']);
        });
    }

    private function kobo(mixed $naira): int
    {
        return (int) round(((float) $naira) * 100);
    }

    private function naira(int $kobo): string
    {
        return number_format($kobo / 100, 2, '.', '');
    }

    private function backfillCreditedAmounts(): void
    {
        $invoiceTotals = DB::table('invoices')->pluck('amount', 'id');
        $remainingByInvoice = [];

        $payments = DB::table('payments')
            ->where('status', 'successful')
            ->orderByRaw('paid_at IS NULL')
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get(['id', 'invoice_id', 'amount', 'overpayment_amount', 'reconciliation_flag']);

        foreach ($payments as $payment) {
            $amountKobo = $this->kobo($payment->amount);

            if ($payment->invoice_id === null || !isset($invoiceTotals[$payment->invoice_id])) {
                $creditedKobo = 0;
            } else {
                $invoiceId = (int) $payment->invoice_id;
                $remainingByInvoice[$invoiceId] ??= $this->kobo($invoiceTotals[$invoiceId]);
                $creditedKobo = min($amountKobo, max(0, $remainingByInvoice[$invoiceId]));
                $remainingByInvoice[$invoiceId] -= $creditedKobo;
            }

            $excessKobo = $amountKobo - $creditedKobo;
            $update = ['credited_amount' => $this->naira($creditedKobo)];

            if ($excessKobo > $this->kobo($payment->overpayment_amount ?? 0)) {
                $update['overpayment_amount'] = $this->naira($excessKobo);
            }
            if ($excessKobo > 0 && empty($payment->reconciliation_flag)) {
                $update['reconciliation_flag'] = $payment->invoice_id ? 'overpayment' : 'orphaned_payment';
            }

            DB::table('payments')->where('id', $payment->id)->update($update);
        }
    }

    private function backfillRefundCreditedAmounts(): void
    {
        $payments = DB::table('payments')
            ->where('status', 'successful')
            ->get(['id', 'amount', 'credited_amount', 'overpayment_amount'])
            ->keyBy('id');

        $refunds = DB::table('refunds')
            ->where('status', 'processed')
            ->orderByRaw('processed_at IS NULL')
            ->orderBy('processed_at')
            ->orderBy('id')
            ->get(['id', 'payment_id', 'amount']);

        // Excess-first allocation per payment, chronological.
        $refundedSoFar = [];
        foreach ($refunds as $refund) {
            $payment = $payments[$refund->payment_id] ?? null;
            if (!$payment) {
                continue;
            }

            $amountKobo = $this->kobo($payment->amount);
            $creditedKobo = $payment->credited_amount !== null
                ? $this->kobo($payment->credited_amount)
                : max(0, $amountKobo - $this->kobo($payment->overpayment_amount ?? 0));
            $excessKobo = max(0, $amountKobo - $creditedKobo);

            $priorKobo = $refundedSoFar[$refund->payment_id] ?? 0;
            $refundKobo = $this->kobo($refund->amount);
            $creditedPortionKobo = max(0, min(
                $refundKobo,
                $priorKobo + $refundKobo - $excessKobo,
            ));
            $refundedSoFar[$refund->payment_id] = $priorKobo + $refundKobo;

            DB::table('refunds')->where('id', $refund->id)->update([
                'credited_amount' => $this->naira($creditedPortionKobo),
            ]);
        }
    }
};
