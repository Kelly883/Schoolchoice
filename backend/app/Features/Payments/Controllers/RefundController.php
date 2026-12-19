<?php

namespace App\Features\Payments\Controllers;

use App\Features\Payments\Services\PaymentException;
use App\Features\Payments\Services\PaymentPresenter;
use App\Features\Payments\Services\RefundService;
use App\Http\Controllers\Controller;
use App\Models\Refund;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Refund endpoints. All money/state logic lives in RefundService.
 *
 * Parent: request + view own refunds (scoped to payments they made, so
 * admin-initiated refunds on their payments are visible too; another
 * parent's payment/refund is a 404, never a 403 leak).
 * Admin (super_admin/school_admin/finance_officer): queue, initiate,
 * approve, reject, retry, refresh.
 */
class RefundController extends Controller
{
    // ------------------------------------------------------------------
    // Parent
    // ------------------------------------------------------------------

    public function parentIndex(Request $request): JsonResponse
    {
        $refunds = Refund::with(['payment.invoice.student', 'invoice.student'])
            ->whereHas('payment', fn ($q) => $q->where('user_id', $request->user()->id))
            ->latest()
            ->get()
            ->map(fn (Refund $r) => PaymentPresenter::refund($r));

        return response()->json(['success' => true, 'data' => $refunds]);
    }

    public function parentShow(Request $request, int $id): JsonResponse
    {
        $refund = Refund::with(['payment.invoice.student', 'invoice.student'])
            ->whereHas('payment', fn ($q) => $q->where('user_id', $request->user()->id))
            ->find($id);

        if (!$refund) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::refund($refund),
        ]);
    }

    public function parentStore(Request $request, RefundService $refunds): JsonResponse
    {
        $validated = $request->validate([
            'payment_id' => 'required|integer',
            'amount' => 'nullable|numeric|gt:0|max:99999999.99',
            'reason' => 'required|string|min:3|max:1000',
        ]);

        $idempotencyKey = $this->idempotencyKey($request);
        if ($idempotencyKey === false) {
            return $this->idempotencyKeyTooLong();
        }

        try {
            $refund = $refunds->requestByParent(
                $request->user(),
                (int) $validated['payment_id'],
                $validated['amount'] ?? null,
                $validated['reason'],
                $idempotencyKey,
            );
        } catch (PaymentException $e) {
            return $this->error($e);
        }

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::refund($refund->load(['payment', 'invoice'])),
        ], 201);
    }

    // ------------------------------------------------------------------
    // Admin
    // ------------------------------------------------------------------

    public function adminIndex(Request $request): JsonResponse
    {
        $query = Refund::with(['payment.invoice.student', 'invoice.student', 'requestedBy'])->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('gateway')) {
            $query->where('gateway', $request->query('gateway'));
        }
        if ($request->filled('payment_id')) {
            $query->where('payment_id', (int) $request->query('payment_id'));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (Refund $r) => PaymentPresenter::refund($r));

        return response()->json(['success' => true, 'data' => $paginator]);
    }

    public function adminShow(int $id): JsonResponse
    {
        $refund = Refund::with(['payment.invoice.student', 'invoice.student', 'requestedBy'])->find($id);

        if (!$refund) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::refund($refund),
        ]);
    }

    /**
     * Admin-initiated refund: creates a `requested` refund under the
     * same caps as a parent request. Approval stays a separate step.
     */
    public function adminStore(Request $request, RefundService $refunds): JsonResponse
    {
        $validated = $request->validate([
            'payment_id' => 'required|integer',
            'amount' => 'nullable|numeric|gt:0|max:99999999.99',
            'reason' => 'required|string|min:3|max:1000',
        ]);

        $idempotencyKey = $this->idempotencyKey($request);
        if ($idempotencyKey === false) {
            return $this->idempotencyKeyTooLong();
        }

        try {
            $refund = $refunds->initiateByAdmin(
                $request->user(),
                (int) $validated['payment_id'],
                $validated['amount'] ?? null,
                $validated['reason'],
                $idempotencyKey,
            );
        } catch (PaymentException $e) {
            return $this->error($e);
        }

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::refund($refund->load(['payment', 'invoice', 'requestedBy'])),
        ], 201);
    }

    public function approve(Request $request, int $id, RefundService $refunds): JsonResponse
    {
        $refund = Refund::find($id);
        if (!$refund) {
            return $this->notFound();
        }

        try {
            $result = $refunds->approve($request->user(), $refund);
        } catch (PaymentException $e) {
            return $this->error($e);
        }

        return $this->gatewayResult($result);
    }

    public function reject(Request $request, int $id, RefundService $refunds): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:1000',
        ]);

        $refund = Refund::find($id);
        if (!$refund) {
            return $this->notFound();
        }

        try {
            $rejected = $refunds->reject($request->user(), $refund, $validated['reason']);
        } catch (PaymentException $e) {
            return $this->error($e);
        }

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::refund($rejected->load(['payment', 'invoice', 'requestedBy'])),
        ]);
    }

    public function retry(Request $request, int $id, RefundService $refunds): JsonResponse
    {
        $refund = Refund::find($id);
        if (!$refund) {
            return $this->notFound();
        }

        try {
            $result = $refunds->retry($request->user(), $refund);
        } catch (PaymentException $e) {
            return $this->error($e);
        }

        return $this->gatewayResult($result);
    }

    public function refresh(Request $request, int $id, RefundService $refunds): JsonResponse
    {
        $refund = Refund::find($id);
        if (!$refund) {
            return $this->notFound();
        }

        $result = $refunds->refresh($request->user(), $refund);

        return $this->gatewayResult($result);
    }

    /**
     * Resolve a parked amount mismatch: accept the gateway amount
     * (processed-confirmed only; accounting adjusts to what actually
     * left), mark failed only with explicit proof no money left
     * (proof_confirmed=true), or manually confirm a no-id in-flight
     * refund as processed with proof (proof_confirmed=true +
     * proof_reference, optional gateway_amount).
     */
    public function resolveMismatch(Request $request, int $id, RefundService $refunds): JsonResponse
    {
        // `action` is canonical; `resolution` accepted as an alias.
        if (!$request->filled('action') && $request->filled('resolution')) {
            $request->merge(['action' => $request->input('resolution')]);
        }
        $validated = $request->validate([
            'action' => 'required|in:accept_gateway_amount,accept_original_only,mark_failed,manual_confirm_processed',
            'proof_confirmed' => 'nullable|boolean',
            'proof_reference' => 'nullable|string|max:255',
            'gateway_amount' => 'nullable|numeric|gt:0|max:99999999.99',
            'expected_gateway_amount' => 'nullable|numeric|gte:0|max:99999999.99',
        ]);

        $refund = Refund::find($id);
        if (!$refund) {
            return $this->notFound();
        }

        try {
            $resolved = $refunds->resolveMismatch(
                $request->user(),
                $refund,
                $validated['action'],
                (bool) ($validated['proof_confirmed'] ?? false),
                $validated['proof_reference'] ?? null,
                $validated['gateway_amount'] ?? null,
                isset($validated['expected_gateway_amount'])
                    ? \App\Features\Payments\Services\PaymentService::kobo(
                        $validated['expected_gateway_amount']
                    ) : null,
            );
        } catch (PaymentException $e) {
            return $this->error($e);
        }

        return response()->json([
            'success' => true,
            'data' => PaymentPresenter::refund($resolved->load(['payment', 'invoice', 'requestedBy'])),
        ]);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Gateway outcomes: accepted/confirmed is 200 with the refund; a
     * gateway refusal or unknown outcome is 502 but still carries the
     * refund's truthful state so the UI can show failure + retry.
     *
     * @param  array{refund: Refund, gateway_error: ?string}  $result
     */
    private function gatewayResult(array $result): JsonResponse
    {
        $refund = $result['refund']->load(['payment', 'invoice', 'requestedBy']);
        $data = PaymentPresenter::refund($refund);

        if ($result['gateway_error'] !== null) {
            return response()->json([
                'success' => false,
                'message' => $result['gateway_error'],
                'data' => $data,
            ], 502);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** @return string|null|false null = absent, false = too long */
    private function idempotencyKey(Request $request): string|null|false
    {
        $key = $request->header('Idempotency-Key');
        if ($key !== null && strlen($key) > 255) {
            return false;
        }

        return $key;
    }

    private function idempotencyKeyTooLong(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Idempotency-Key is too long.',
        ], 422);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Refund not found.',
        ], 404);
    }

    private function error(PaymentException $e): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $e->getMessage(),
        ], $e->status);
    }
}
