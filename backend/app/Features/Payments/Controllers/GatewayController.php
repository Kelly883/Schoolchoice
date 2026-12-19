<?php

namespace App\Features\Payments\Controllers;

use App\Features\Payments\Services\PaymentException;
use App\Features\Payments\Services\PaymentPresenter;
use App\Features\Payments\Services\PaymentService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shared initialize/verify handling for both gateways; all money logic
 * lives in PaymentService.
 */
abstract class GatewayController extends Controller
{
    abstract protected function gateway(): string;

    public function initialize(Request $request, PaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => 'required|integer|exists:invoices,id',
            'amount' => 'nullable|numeric|gt:0|max:99999999.99',
            'email' => 'nullable|email|max:255',
            'currency' => 'nullable|in:NGN',
        ]);

        $idempotencyKey = $request->header('Idempotency-Key');
        if ($idempotencyKey !== null && strlen($idempotencyKey) > 255) {
            return response()->json([
                'success' => false,
                'message' => 'Idempotency-Key is too long.',
            ], 422);
        }

        try {
            $result = $payments->initialize(
                $request->user(),
                $this->gateway(),
                (int) $validated['invoice_id'],
                $validated['amount'] ?? null,
                $validated['email'] ?? null,
                $idempotencyKey,
            );
        } catch (PaymentException $e) {
            return $this->error($e);
        }

        $payment = $result['payment'];

        return response()->json([
            'success' => true,
            'data' => [
                'payment' => PaymentPresenter::payment($payment),
                'reference' => $payment->gateway_reference,
                'authorization_url' => $result['authorization_url'],
            ],
        ]);
    }

    public function verify(Request $request, PaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'reference' => 'required|string|max:255',
        ]);

        try {
            $result = $payments->verify($request->user(), $this->gateway(), $validated['reference']);
        } catch (PaymentException $e) {
            return $this->error($e);
        }

        $data = [
            'payment' => PaymentPresenter::payment($result['payment']),
            'invoice' => $result['invoice'] ? PaymentPresenter::invoice($result['invoice']) : null,
            'receipt' => $result['receipt'] ? PaymentPresenter::receipt($result['receipt']) : null,
        ];

        if ($result['mismatch']) {
            return response()->json([
                'success' => false,
                'message' => 'Gateway amount or currency does not match this payment. It has been flagged for review and not credited.',
                'data' => $data,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    private function error(PaymentException $e): JsonResponse
    {
        $body = [
            'success' => false,
            'message' => $e->getMessage(),
        ];

        if ($e->payment) {
            $body['data'] = ['payment' => PaymentPresenter::payment($e->payment)];
        }

        return response()->json($body, $e->status);
    }
}
