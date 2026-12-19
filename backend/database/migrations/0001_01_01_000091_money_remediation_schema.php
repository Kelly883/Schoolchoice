<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money remediation round (re-probe P1s). Corrective migration on top
 * of 000090 (which is left untouched: local databases may already
 * have run it, and fresh databases run 000090 then this — the
 * recompute below is idempotent, so both paths converge).
 *
 *  - refunds.gateway_processed_confirmed_at: explicit stored proof
 *    the gateway PROCESSED a refund (money left). Only a processed
 *    signal parks an amount mismatch or lets an admin accept the
 *    gateway amount; a pending signal never settles. Backfilled for
 *    existing parked rows whose stored gateway response already
 *    shows a processed terminal status.
 *  - Credited-amount recompute with CHRONOLOGICAL NETTING including
 *    refunds (000090 allocated payments against the invoice total
 *    ignoring refunds, so repay-after-refund credited the original
 *    payment and left the repayment as excess, reopened invoices
 *    were never repaired, and refund credited portions were uncapped
 *    against the payment's credited amount):
 *      * Events (successful payments, processed refunds) are walked
 *        in timestamp order per invoice. A payment credits
 *        min(amount, invoice total - net allocated so far); a
 *        processed refund consumes its payment's excess first and
 *        its credited portion (capped at the payment's credited
 *        amount and at the invoice's net allocation) de-allocates.
 *        A repayment after a refund therefore credits against the
 *        reopened balance.
 *      * payments.credited_amount / overpayment_amount are rewritten
 *        from the netting; reconciliation_flag is raised/cleared for
 *        overpayment/orphaned excess only (other flags untouched).
 *      * refunds.credited_amount is rewritten, capped at the
 *        payment's credited amount (0 when the payment is missing,
 *        not successful, or has no invoice).
 *      * payments.refunded_amount is rewritten as processed refunds
 *        capped at the payment amount.
 *      * Invoices touched by those events have paid_amount/status/
 *        paid_at repaired from the final net allocation. Invoices
 *        with no successful payments or processed refunds are left
 *        alone (their paid_amount may be manual/cash bookkeeping).
 *    up() is safe to re-run (column-existence guard + idempotent
 *    recompute) so tests and operators can re-apply the correction.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('refunds', 'gateway_processed_confirmed_at')) {
            Schema::table('refunds', function (Blueprint $table) {
                $table->timestamp('gateway_processed_confirmed_at')->nullable();
            });
        }

        $this->backfillProcessedConfirmation();
        $this->recomputeCreditedAmounts();
    }

    public function down(): void
    {
        if (Schema::hasColumn('refunds', 'gateway_processed_confirmed_at')) {
            Schema::table('refunds', function (Blueprint $table) {
                $table->dropColumn('gateway_processed_confirmed_at');
            });
        }
        // The credited-amount recompute is a data correction and is
        // deliberately not reversed.
    }

    private function kobo(mixed $naira): int
    {
        return (int) round(((float) $naira) * 100);
    }

    private function naira(int $kobo): string
    {
        return number_format($kobo / 100, 2, '.', '');
    }

    private function backfillProcessedConfirmation(): void
    {
        $rows = DB::table('refunds')
            ->whereNull('gateway_processed_confirmed_at')
            ->whereNotNull('gateway_amount')
            ->whereNull('resolution')
            ->whereIn('status', ['processing', 'approved', 'failed'])
            ->get(['id', 'gateway_response', 'updated_at']);

        foreach ($rows as $row) {
            $response = is_string($row->gateway_response)
                ? json_decode($row->gateway_response, true)
                : $row->gateway_response;
            $status = strtolower((string) (is_array($response) ? ($response['status'] ?? '') : ''));
            if (in_array($status, ['processed', 'completed', 'success', 'successful'], true)) {
                DB::table('refunds')->where('id', $row->id)->update([
                    'gateway_processed_confirmed_at' => $row->updated_at ?? now(),
                ]);
            }
        }
    }

    private function recomputeCreditedAmounts(): void
    {
        $invoices = DB::table('invoices')->get(['id', 'amount', 'paid_amount', 'status', 'paid_at'])
            ->keyBy('id');

        $payments = DB::table('payments')
            ->where('status', 'successful')
            ->get(['id', 'invoice_id', 'amount', 'paid_at', 'created_at', 'reconciliation_flag'])
            ->keyBy('id');

        $refunds = DB::table('refunds')
            ->where('status', 'processed')
            ->get(['id', 'payment_id', 'invoice_id', 'amount', 'processed_at', 'created_at']);

        // Chronological event stream: payments before refunds on a
        // timestamp tie (a refund cannot precede its payment), then id.
        $events = [];
        foreach ($payments as $payment) {
            $events[] = [
                'type' => 'payment',
                'at' => $payment->paid_at ?? $payment->created_at,
                'id' => (int) $payment->id,
                'row' => $payment,
            ];
        }
        foreach ($refunds as $refund) {
            $events[] = [
                'type' => 'refund',
                'at' => $refund->processed_at ?? $refund->created_at,
                'id' => (int) $refund->id,
                'row' => $refund,
            ];
        }
        usort($events, function ($a, $b) {
            $byTime = strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? ''));
            if ($byTime !== 0) {
                return $byTime;
            }
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'payment' ? -1 : 1;
            }

            return $a['id'] <=> $b['id'];
        });

        $netByInvoice = [];        // invoice_id => credited kobo currently allocated
        $touchedInvoices = [];     // invoice_id => last event timestamp
        $creditedByPayment = [];   // payment_id => credited kobo
        $refundedByPayment = [];   // payment_id => processed refund kobo so far
        $refundCreditedByPayment = []; // payment_id => credited portions so far

        foreach ($events as $event) {
            if ($event['type'] === 'payment') {
                $payment = $event['row'];
                $amountKobo = $this->kobo($payment->amount);
                $invoiceId = $payment->invoice_id !== null ? (int) $payment->invoice_id : null;

                if ($invoiceId === null || !isset($invoices[$invoiceId])) {
                    $creditedKobo = 0;
                } else {
                    $totalKobo = $this->kobo($invoices[$invoiceId]->amount);
                    $net = $netByInvoice[$invoiceId] ?? 0;
                    $creditedKobo = min($amountKobo, max(0, $totalKobo - $net));
                    $netByInvoice[$invoiceId] = $net + $creditedKobo;
                    $touchedInvoices[$invoiceId] = $event['at'];
                }
                $creditedByPayment[(int) $payment->id] = $creditedKobo;

                $excessKobo = $amountKobo - $creditedKobo;
                $update = [
                    'credited_amount' => $this->naira($creditedKobo),
                    'overpayment_amount' => $this->naira($excessKobo),
                ];
                if ($excessKobo > 0
                    && (empty($payment->reconciliation_flag)
                        || in_array($payment->reconciliation_flag, ['overpayment', 'orphaned_payment'], true))) {
                    $update['reconciliation_flag'] = $invoiceId !== null && isset($invoices[$invoiceId])
                        ? 'overpayment'
                        : 'orphaned_payment';
                } elseif ($excessKobo === 0
                    && in_array($payment->reconciliation_flag, ['overpayment', 'orphaned_payment'], true)) {
                    $update['reconciliation_flag'] = null;
                }
                DB::table('payments')->where('id', $payment->id)->update($update);
                continue;
            }

            // Processed refund: excess-first against its payment,
            // credited portion capped at the payment's credited
            // amount and at the invoice's net allocation.
            $refund = $event['row'];
            $refundKobo = $this->kobo($refund->amount);
            $paymentId = (int) $refund->payment_id;
            $payment = $payments[$paymentId] ?? null;

            $creditedPortionKobo = 0;
            if ($payment !== null) {
                $paymentAmountKobo = $this->kobo($payment->amount);
                // A refund timestamped before its payment's paid_at is
                // anomalous; the payment event has not run yet, so its
                // credited amount is not yet known. Treat the whole
                // payment as excess for this refund rather than
                // inventing credited money (invoice repair below uses
                // the final net, which stays consistent).
                $paymentCreditedKobo = $creditedByPayment[$paymentId] ?? 0;
                $excessKobo = max(0, $paymentAmountKobo - $paymentCreditedKobo);
                $priorRefundedKobo = $refundedByPayment[$paymentId] ?? 0;
                $priorCreditedKobo = $refundCreditedByPayment[$paymentId] ?? 0;

                $creditedPortionKobo = max(0, min(
                    $refundKobo,
                    $priorRefundedKobo + $refundKobo - $excessKobo,
                    $paymentCreditedKobo - $priorCreditedKobo,
                ));

                $invoiceId = $payment->invoice_id !== null ? (int) $payment->invoice_id : null;
                if ($invoiceId !== null && isset($invoices[$invoiceId])) {
                    $creditedPortionKobo = min(
                        $creditedPortionKobo,
                        max(0, $netByInvoice[$invoiceId] ?? 0),
                    );
                    $netByInvoice[$invoiceId] = ($netByInvoice[$invoiceId] ?? 0) - $creditedPortionKobo;
                    $touchedInvoices[$invoiceId] = $event['at'];
                } else {
                    $creditedPortionKobo = 0;
                }

                $refundedByPayment[$paymentId] = $priorRefundedKobo + $refundKobo;
                $refundCreditedByPayment[$paymentId] = $priorCreditedKobo + $creditedPortionKobo;
            }

            DB::table('refunds')->where('id', $refund->id)->update([
                'credited_amount' => $this->naira($creditedPortionKobo),
            ]);
        }

        // payments.refunded_amount from processed refunds, capped.
        foreach ($payments as $payment) {
            $refundedKobo = min(
                $this->kobo($payment->amount),
                $refundedByPayment[(int) $payment->id] ?? 0,
            );
            DB::table('payments')->where('id', $payment->id)->update([
                'refunded_amount' => $this->naira($refundedKobo),
            ]);
        }

        // Repair touched invoices from the final net allocation.
        foreach ($touchedInvoices as $invoiceId => $lastEventAt) {
            $invoice = $invoices[$invoiceId];
            $totalKobo = $this->kobo($invoice->amount);
            $paidKobo = max(0, min($totalKobo, $netByInvoice[$invoiceId] ?? 0));
            $fullyPaid = $totalKobo > 0 && $paidKobo >= $totalKobo;

            DB::table('invoices')->where('id', $invoiceId)->update([
                'paid_amount' => $this->naira($paidKobo),
                'status' => $fullyPaid ? 'paid' : ($paidKobo > 0 ? 'partial' : 'pending'),
                'paid_at' => $fullyPaid ? ($invoice->paid_at ?? $lastEventAt) : null,
            ]);
        }
    }
};
