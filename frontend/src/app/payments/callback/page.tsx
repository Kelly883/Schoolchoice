'use client';

import { Suspense, useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { Alert, Button, Card, CardContent } from '@/components/ui';
import { tokenStorage } from '@/lib/api/client';
import { parseApiError } from '@/lib/api/errors';
import {
  clearPendingPayment,
  paymentsService,
  readPendingPayment,
  type PaymentGateway,
  type VerifyPaymentResult,
} from '@/lib/api/payments';
import { formatMoney } from '@/lib/utils/money';
import {
  admissionsService,
  clearPendingApplicationFee,
  readPendingApplicationFee,
} from '@/lib/api/admissions';
import type { ApplicationFee } from '@/types';
import { LoadingState } from '@/features/payments/ui';

/**
 * Landing page for gateway redirects after checkout.
 *
 * Paystack returns ?reference=…&trxref=…; Flutterwave returns
 * ?tx_ref=…&transaction_id=…&status=…. The gateway is identified from the
 * reference prefix (PAY- / FLW-), falling back to the pending-payment
 * marker stored in sessionStorage before redirecting to checkout.
 *
 * Nothing is shown as successful until the API verify call confirms it.
 * The route sits outside /parent and /admin so the API client's 401
 * interceptor does not bounce the user mid-verification; a missing token
 * is handled here with a sign-in prompt instead.
 */

type CallbackState =
  | { kind: 'verifying' }
  | { kind: 'missing-reference' }
  | { kind: 'signed-out'; reference: string }
  | { kind: 'unknown-gateway'; reference: string }
  | { kind: 'verified'; result: VerifyPaymentResult }
  | { kind: 'fee-verified'; paymentStatus: string; fee: ApplicationFee }
  | { kind: 'error'; message: string };

function gatewayFromReference(reference: string): PaymentGateway | null {
  const upper = reference.toUpperCase();
  if (upper.startsWith('PAY-')) return 'paystack';
  if (upper.startsWith('FLW-')) return 'flutterwave';
  return null;
}

function CallbackContent() {
  const searchParams = useSearchParams();
  const [state, setState] = useState<CallbackState>({ kind: 'verifying' });
  const startedRef = useRef(false);

  // Paystack: reference/trxref. Flutterwave: tx_ref is our reference;
  // transaction_id is Flutterwave's own id, used only if tx_ref is absent.
  const reference =
    searchParams.get('reference') ||
    searchParams.get('trxref') ||
    searchParams.get('tx_ref') ||
    searchParams.get('transaction_id') ||
    '';

  const verify = useCallback(async () => {
    if (!reference) {
      setState({ kind: 'missing-reference' });
      return;
    }

    // Application-fee payments are made by applicants without a login:
    // verify them with the tracking credentials stored before the
    // gateway redirect, instead of asking them to sign in.
    const pendingFee = readPendingApplicationFee();
    if (pendingFee && pendingFee.reference === reference) {
      setState({ kind: 'verifying' });
      try {
        const result = await admissionsService.verifyApplicationFee(
          {
            applicationNumber: pendingFee.applicationNumber,
            applicantEmail: pendingFee.applicantEmail,
            trackingToken: pendingFee.trackingToken,
          },
          pendingFee.gateway,
          reference
        );
        if (result.paymentStatus !== 'pending') {
          clearPendingApplicationFee();
        }
        setState({
          kind: 'fee-verified',
          paymentStatus: result.paymentStatus,
          fee: result.fee,
        });
      } catch (err) {
        setState({
          kind: 'error',
          message: parseApiError(
            err,
            'We could not verify this payment just now.'
          ).message,
        });
      }
      return;
    }

    if (!tokenStorage.get()) {
      setState({ kind: 'signed-out', reference });
      return;
    }

    const pending = readPendingPayment();
    const gateway =
      gatewayFromReference(reference) ??
      (pending && pending.reference === reference ? pending.gateway : null) ??
      pending?.gateway ??
      null;

    if (!gateway) {
      setState({ kind: 'unknown-gateway', reference });
      return;
    }

    setState({ kind: 'verifying' });
    try {
      const result = await paymentsService.verify(gateway, reference);
      if (result.payment.status !== 'pending') {
        clearPendingPayment();
      }
      setState({ kind: 'verified', result });
    } catch (err) {
      setState({
        kind: 'error',
        message: parseApiError(
          err,
          'We could not verify this payment just now.'
        ).message,
      });
    }
  }, [reference]);

  useEffect(() => {
    // Guard against React StrictMode double-invoking the effect; the
    // "Check again" button calls verify() directly for a manual re-check.
    if (startedRef.current) return;
    startedRef.current = true;
    void verify();
  }, [verify]);

  return (
    <div className="flex min-h-screen items-center justify-center bg-neutral-50 px-4 py-10">
      <Card className="w-full max-w-md">
        <CardContent>
          <div className="space-y-4 py-2 text-center">
            <h1 className="text-2xl font-bold text-neutral-900">Payment</h1>

            {state.kind === 'verifying' && (
              <LoadingState label="Confirming your payment with the provider…" />
            )}

            {state.kind === 'missing-reference' && (
              <>
                <Alert variant="warning">
                  This page confirms a payment after checkout, but no payment
                  reference was provided, so there is nothing to verify.
                </Alert>
                <p className="text-sm text-neutral-600">
                  If you just paid, check your payment history — a confirmed
                  payment will be listed there.
                </p>
                <div className="flex flex-col gap-2">
                  <Link href="/parent/payments" className="btn-primary btn-md">
                    View payment history
                  </Link>
                  <Link href="/parent/fees" className="btn-outline btn-md">
                    View fees & balances
                  </Link>
                </div>
              </>
            )}

            {state.kind === 'signed-out' && (
              <>
                <Alert variant="warning">
                  You need to be signed in to confirm this payment (reference{' '}
                  {state.reference}). Sign in, then check your payment history —
                  if the payment went through, it will be recorded there.
                </Alert>
                <Link href="/login" className="btn-primary btn-md inline-flex">
                  Sign in
                </Link>
              </>
            )}

            {state.kind === 'unknown-gateway' && (
              <>
                <Alert variant="error">
                  We could not tell which payment provider reference{' '}
                  {state.reference} belongs to, so it could not be verified
                  automatically. Please check your payment history, and contact
                  the school office if a payment you made is not reflected.
                </Alert>
                <Link href="/parent/payments" className="btn-primary btn-md inline-flex">
                  View payment history
                </Link>
              </>
            )}

            {state.kind === 'error' && (
              <>
                <Alert variant="error">
                  {state.message} This does not necessarily mean the payment
                  failed — it may still be processing.
                </Alert>
                <div className="flex flex-col gap-2">
                  <Button onClick={() => void verify()}>Check again</Button>
                  <Link href="/parent/payments" className="btn-outline btn-md">
                    View payment history
                  </Link>
                </div>
              </>
            )}

            {state.kind === 'fee-verified' && state.paymentStatus === 'successful' && (
              <>
                <Alert variant="success" title="Application fee paid">
                  {formatMoney(state.fee?.amount)} received. Your application
                  will now move to review.
                </Alert>
                <Link href="/admissions/track" className="btn-primary btn-md inline-flex">
                  Track your application
                </Link>
              </>
            )}

            {state.kind === 'fee-verified' && state.paymentStatus === 'pending' && (
              <>
                <Alert variant="warning" title="Payment still processing">
                  The provider has not confirmed this payment yet. Please check
                  your application status again in a few minutes.
                </Alert>
                <div className="flex flex-col gap-2">
                  <Button onClick={() => void verify()}>Check again</Button>
                  <Link href="/admissions/track" className="btn-outline btn-md">
                    Track your application
                  </Link>
                </div>
              </>
            )}

            {state.kind === 'fee-verified' && state.paymentStatus === 'failed' && (
              <>
                <Alert variant="error" title="Payment failed">
                  This payment was not successful and no amount has been
                  applied. You can try again from the tracking page.
                </Alert>
                <Link href="/admissions/track" className="btn-primary btn-md inline-flex">
                  Try paying again
                </Link>
              </>
            )}

            {state.kind === 'verified' && state.result.payment.status === 'successful' && (
              <>
                <Alert variant="success" title="Payment successful">
                  {formatMoney(
                    state.result.payment.amount,
                    state.result.payment.currency
                  )}{' '}
                  received
                  {state.result.receipt
                    ? ` · Receipt ${state.result.receipt.receipt_number}`
                    : ''}
                  .
                </Alert>
                {state.result.invoice && (
                  <p className="text-sm text-neutral-600">
                    Invoice #{state.result.invoice.id} balance is now{' '}
                    {formatMoney(state.result.invoice.balance)}.
                  </p>
                )}
                <div className="flex flex-col gap-2">
                  <Link href="/parent/fees" className="btn-primary btn-md">
                    View fees & balances
                  </Link>
                  <Link href="/parent/payments" className="btn-outline btn-md">
                    View payment history & receipts
                  </Link>
                </div>
              </>
            )}

            {state.kind === 'verified' && state.result.payment.status === 'pending' && (
              <>
                <Alert variant="warning" title="Payment still processing">
                  The provider has not confirmed this payment yet, so it has not
                  been applied to the invoice. Please check your payments page
                  again in a few minutes.
                  {state.result.message ? ` (${state.result.message})` : ''}
                </Alert>
                <div className="flex flex-col gap-2">
                  <Button onClick={() => void verify()}>Check again</Button>
                  <Link href="/parent/payments" className="btn-outline btn-md">
                    View payment history
                  </Link>
                </div>
              </>
            )}

            {state.kind === 'verified' && state.result.payment.status === 'failed' && (
              <>
                <Alert variant="error" title="Payment failed">
                  This payment was not successful and no amount has been applied
                  to the invoice. You can try again from the fees page.
                  {state.result.message ? ` Reason: ${state.result.message}` : ''}
                </Alert>
                <div className="flex flex-col gap-2">
                  <Link href="/parent/fees" className="btn-primary btn-md">
                    Try paying again
                  </Link>
                  <Link href="/parent/payments" className="btn-outline btn-md">
                    View payment history
                  </Link>
                </div>
              </>
            )}
          </div>
        </CardContent>
      </Card>
    </div>
  );
}

export default function PaymentCallbackPage() {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center bg-neutral-50 px-4">
          <LoadingState label="Loading…" />
        </div>
      }
    >
      <CallbackContent />
    </Suspense>
  );
}
