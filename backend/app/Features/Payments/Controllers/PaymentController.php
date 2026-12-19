<?php

namespace App\Features\Payments\Controllers;

use App\Features\Payments\Services\PaymentException;
use App\Features\Payments\Services\PaymentPresenter;
use App\Features\Payments\Services\PaymentService;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    /**
     * Admin payment list (?status, ?gateway), paginated, with
     * invoice + student summary.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Payment::with(['invoice.student', 'refunds'])->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('gateway')) {
            $query->where('gateway', $request->query('gateway'));
        }
        if ($request->boolean('flagged')) {
            // Match the presenter: flagged = reconciliation_flag set
            // OR metadata.flagged (amount/currency mismatch parks).
            $query->where(function ($q) {
                $q->whereNotNull('reconciliation_flag')
                    ->orWhere('metadata->flagged', true);
            });
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (Payment $p) => PaymentPresenter::payment($p));

        return response()->json([
            'success' => true,
            'data' => $paginator,
        ]);
    }

    /**
     * Admin: flagged payment reconciliations (signed gateway successes
     * that matched no payment, or a failed payment). Money may have
     * moved; these need manual resolution.
     */
    public function reconciliations(Request $request): JsonResponse
    {
        $query = \App\Models\PaymentReconciliation::with('payment.invoice.student')->latest();
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn ($r) => self::reconciliation($r));

        return response()->json(['success' => true, 'data' => $paginator]);
    }

    /**
     * Admin: resolve a flagged reconciliation.
     * Body: {action: credit|refund|adjust|adjust_distinct|dismiss, reason?, invoice_id?,
     * expected_amount?, expected_gateway_status?} (adjust = refund-out discrepancy
     * accounting, delta-only for a possible duplicate; adjust_distinct confirms a
     * possible duplicate is separate money; expected_* is the review CAS, and
     * expected_amount is required server-side for dismiss/merge)
     * reason is required for dismiss; invoice_id is required to credit
     * an unknown-reference record. Already resolved -> 409.
     * Same admin/finance roles as the list endpoint (route group).
     */
    public function resolveReconciliation(Request $request, int $id, PaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'action' => 'required|in:credit,refund,adjust,adjust_distinct,dismiss',
            'reason' => 'nullable|string|max:1000',
            'invoice_id' => 'nullable|integer',
            'expected_amount' => 'nullable|numeric|min:-99999999.99|max:99999999.99',
            'expected_gateway_status' => 'nullable|string|max:32',
        ]);

        if ($validated['action'] === 'dismiss' && trim((string) ($validated['reason'] ?? '')) === '') {
            return response()->json([
                'success' => false,
                'message' => 'A reason is required to dismiss a reconciliation record.',
            ], 422);
        }

        $record = PaymentReconciliation::find($id);
        if (!$record) {
            return response()->json([
                'success' => false,
                'message' => 'Payment reconciliation not found.',
            ], 404);
        }

        try {
            $result = $payments->resolveReconciliation(
                $request->user(),
                $record,
                $validated['action'],
                $validated['reason'] ?? null,
                isset($validated['invoice_id']) ? (int) $validated['invoice_id'] : null,
                isset($validated['expected_amount'])
                    ? PaymentService::kobo($validated['expected_amount']) : null,
                $validated['expected_gateway_status'] ?? null,
            );
        } catch (PaymentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->status);
        }

        $resolved = $result['record']->load('payment.invoice.student');

        return response()->json([
            'success' => true,
            'data' => array_merge(self::reconciliation($resolved), [
                'refund' => $result['refund']
                    ? PaymentPresenter::refund($result['refund']->load(['payment', 'invoice']))
                    : null,
            ]),
        ]);
    }

    private static function reconciliation(PaymentReconciliation $r): array
    {
        return [
            'id' => $r->id,
            'gateway' => $r->gateway,
            'gateway_reference' => $r->gateway_reference,
            'payment_id' => $r->payment_id,
            'amount' => $r->amount === null ? null : PaymentPresenter::money($r->amount),
            'currency' => $r->currency,
            'status' => $r->status,
            'reason' => $r->reason,
            'payer_email' => $r->payer_email,
            'resolved_by' => $r->resolved_by,
            'resolved_at' => $r->resolved_at?->toIso8601String(),
            'resolution_reason' => $r->resolution_reason,
            'refund_id' => $r->refund_id,
            'gateway_status' => $r->payload['gateway_status'] ?? null,
            'possible_duplicate' => (bool) ($r->payload['possible_duplicate'] ?? false),
            'possible_duplicate_of_entry_id' => $r->payload['possible_duplicate_of_entry_id'] ?? null,
            'possible_duplicate_of_refund_id' => $r->payload['possible_duplicate_of_refund_id'] ?? null,
            'accounted_amount' => isset($r->payload['accounted_amount'])
                ? PaymentPresenter::money($r->payload['accounted_amount']) : null,
            'delta_amount' => isset($r->payload['delta_amount'])
                ? PaymentPresenter::money($r->payload['delta_amount']) : null,
            'payment' => $r->payment ? PaymentPresenter::payment($r->payment) : null,
            'created_at' => $r->created_at?->toIso8601String(),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The authenticated parent's own payments.
     */
    public function parentIndex(Request $request): JsonResponse
    {
        $payments = Payment::with(['invoice.student', 'refunds'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get()
            ->map(fn (Payment $p) => PaymentPresenter::payment($p));

        return response()->json([
            'success' => true,
            'data' => $payments,
        ]);
    }
}
