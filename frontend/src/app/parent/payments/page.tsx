'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
  Modal,
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { paymentsService } from '@/lib/api/payments';
import { settingsService } from '@/lib/api/settings';
import {
  refundsService,
  refundStatusMeta,
  type PaymentWithRefunds,
  type Refund,
} from '@/lib/api/refunds';
import { formatDate, formatMoney, parseAmount } from '@/lib/utils/money';
import {
  ErrorState,
  LoadingState,
  PaymentStatusBadge,
  gatewayLabel,
  paymentReference,
} from '@/features/payments/ui';
import type { Receipt } from '@/types';

/** Receipt as serialized by the refunds-aware presenter. */
interface ReceiptWithVoid extends Receipt {
  voided_at?: string | null;
  void_reason?: string | null;
  refund_note?: string | null;
}

function refundableOf(payment: PaymentWithRefunds): number {
  const exact = parseAmount(payment.refundable_amount);
  if (exact !== null) return exact;
  const amount = parseAmount(payment.amount) ?? 0;
  const refunded = parseAmount(payment.refunded_amount) ?? 0;
  return Math.max(0, amount - refunded);
}

export default function ParentPaymentsPage() {
  const [payments, setPayments] = useState<PaymentWithRefunds[] | null>(null);
  const [paymentsError, setPaymentsError] = useState('');
  const [receipts, setReceipts] = useState<ReceiptWithVoid[] | null>(null);
  const [receiptsError, setReceiptsError] = useState('');
  const [refunds, setRefunds] = useState<Refund[] | null>(null);
  const [refundsError, setRefundsError] = useState('');

  // Refund request modal
  const [refundTarget, setRefundTarget] = useState<PaymentWithRefunds | null>(null);
  const [refundAmount, setRefundAmount] = useState('');
  const [refundReason, setRefundReason] = useState('');
  const [refundSubmitting, setRefundSubmitting] = useState(false);
  const [refundFormError, setRefundFormError] = useState('');
  const [notice, setNotice] = useState('');
  // Refund gate (backend REFUNDS_ENABLED, default off): fail closed —
  // the request entry point stays hidden until settings confirm
  // refunds are enabled. Read-only refund history always shows.
  const [refundsEnabled, setRefundsEnabled] = useState(false);

  useEffect(() => {
    settingsService
      .school()
      .then((settings) => setRefundsEnabled(settings.refunds_enabled === true))
      .catch(() => setRefundsEnabled(false));
  }, []);

  const load = useCallback(async () => {
    // Load independently so one failing section doesn't hide the others.
    const [paymentsResult, receiptsResult, refundsResult] = await Promise.allSettled([
      paymentsService.getParentPayments(),
      paymentsService.getParentReceipts(),
      refundsService.getParentRefunds(),
    ]);

    if (paymentsResult.status === 'fulfilled') {
      setPayments(paymentsResult.value.items as PaymentWithRefunds[]);
    } else {
      setPayments(null);
      setPaymentsError(
        parseApiError(paymentsResult.reason, 'Could not load your payments.').message
      );
    }

    if (receiptsResult.status === 'fulfilled') {
      setReceipts(receiptsResult.value.items as ReceiptWithVoid[]);
    } else {
      setReceipts(null);
      setReceiptsError(
        parseApiError(receiptsResult.reason, 'Could not load your receipts.').message
      );
    }

    if (refundsResult.status === 'fulfilled') {
      setRefunds(refundsResult.value.items);
    } else {
      setRefunds(null);
      setRefundsError(
        parseApiError(refundsResult.reason, 'Could not load your refunds.').message
      );
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  const retryAll = () => {
    setPaymentsError('');
    setReceiptsError('');
    setRefundsError('');
    void load();
  };

  const openRefundRequest = (payment: PaymentWithRefunds) => {
    setRefundTarget(payment);
    setRefundAmount(refundableOf(payment).toFixed(2));
    setRefundReason('');
    setRefundFormError('');
    setNotice('');
  };

  const submitRefundRequest = async () => {
    if (!refundTarget) return;
    const cap = refundableOf(refundTarget);
    const amount = Number(refundAmount);

    if (!Number.isFinite(amount) || amount <= 0) {
      setRefundFormError('Enter a refund amount greater than zero.');
      return;
    }
    if (amount > cap) {
      setRefundFormError(
        `You can request at most ${formatMoney(cap)} for this payment. Amounts already requested or refunded are excluded.`
      );
      return;
    }
    if (refundReason.trim().length < 3) {
      setRefundFormError('Please give a reason for the refund.');
      return;
    }

    setRefundSubmitting(true);
    setRefundFormError('');
    try {
      await refundsService.requestRefund({
        payment_id: refundTarget.id,
        amount,
        reason: refundReason.trim(),
      });
      setRefundTarget(null);
      setNotice(
        'Refund request submitted. The school will review it — the money is only returned once the refund shows as Refunded below.'
      );
      await load();
    } catch (err) {
      setRefundFormError(
        parseApiError(err, 'Could not submit the refund request.').message
      );
    } finally {
      setRefundSubmitting(false);
    }
  };

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Payment History"
          subtitle="Your payments, receipts and refunds. To pay an outstanding invoice, go to Fees & Balances."
        />

        {notice && <Alert variant="success">{notice}</Alert>}

        {!refundsEnabled && (
          <Alert variant="info">
            Refunds are currently disabled. Existing refund requests and
            their status remain visible below; contact the school office
            if you need help with a payment.
          </Alert>
        )}

        <Card>
          <CardHeader>
            <CardTitle>Payments</CardTitle>
          </CardHeader>
          <CardContent>
            {payments === null && !paymentsError && (
              <LoadingState label="Loading your payments…" />
            )}
            {paymentsError && (
              <ErrorState message={paymentsError} onRetry={retryAll} />
            )}
            {payments !== null && payments.length === 0 && (
              <EmptyState
                title="No payments yet"
                description="Your payment history will appear here once you make a payment."
                action={
                  <Link href="/parent/fees" className="btn-primary btn-md inline-flex">
                    View fees & balances
                  </Link>
                }
              />
            )}
            {payments !== null && payments.length > 0 && (
              <div className="table-wrapper">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Amount</th>
                      <th>Gateway</th>
                      <th>Reference</th>
                      <th>Invoice</th>
                      <th>Date</th>
                      <th>Status</th>
                      <th>Refunded</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody>
                    {payments.map((payment) => {
                      const refundable = refundableOf(payment);
                      const canRequest =
                        refundsEnabled &&
                        payment.status === 'successful' &&
                        refundable > 0;
                      return (
                        <tr key={payment.id}>
                          <td className="font-medium text-neutral-900">
                            {formatMoney(payment.amount, payment.currency)}
                            {payment.credited_amount != null &&
                              Number(payment.credited_amount) !==
                                Number(payment.amount) && (
                                <div className="text-sm font-normal text-neutral-500">
                                  Credited{' '}
                                  {formatMoney(
                                    payment.credited_amount,
                                    payment.currency
                                  )}{' '}
                                  to your invoice
                                  {payment.overpayment_amount != null &&
                                  Number(payment.overpayment_amount) > 0
                                    ? `; overpaid by ${formatMoney(payment.overpayment_amount, payment.currency)}`
                                    : ''}
                                </div>
                              )}
                          </td>
                          <td>{gatewayLabel(payment.gateway)}</td>
                          <td className="break-all">{paymentReference(payment)}</td>
                          <td>
                            {payment.invoice_id ? `#${payment.invoice_id}` : '—'}
                          </td>
                          <td>{formatDate(payment.paid_at ?? payment.created_at)}</td>
                          <td>
                            <PaymentStatusBadge status={payment.status} />
                          </td>
                          <td>
                            {payment.refund_state === 'refunded' ? (
                              <Badge variant="secondary">Fully refunded</Badge>
                            ) : payment.refund_state === 'partially_refunded' ? (
                              <span>
                                {formatMoney(payment.refunded_amount)}{' '}
                                <Badge variant="secondary">Part-refunded</Badge>
                              </span>
                            ) : (
                              '—'
                            )}
                          </td>
                          <td>
                            {canRequest && (
                              <Button
                                variant="outline"
                                size="sm"
                                onClick={() => openRefundRequest(payment)}
                              >
                                Request refund
                              </Button>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Refunds</CardTitle>
          </CardHeader>
          <CardContent>
            {refunds === null && !refundsError && (
              <LoadingState label="Loading your refunds…" />
            )}
            {refundsError && <ErrorState message={refundsError} onRetry={retryAll} />}
            {refunds !== null && refunds.length === 0 && (
              <EmptyState
                title="No refunds"
                description="Refund requests on your payments will appear here with their status."
              />
            )}
            {refunds !== null && refunds.length > 0 && (
              <div className="table-wrapper">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Amount</th>
                      <th>Payment reference</th>
                      <th>Reason</th>
                      <th>Requested</th>
                      <th>Status</th>
                      <th><span className="sr-only">Print</span></th>
                    </tr>
                  </thead>
                  <tbody>
                    {refunds.map((refund) => {
                      const meta = refundStatusMeta(refund.status);
                      return (
                        <tr key={refund.id}>
                          <td className="font-medium text-neutral-900">
                            {formatMoney(refund.amount, refund.currency)}
                          </td>
                          <td className="break-all">
                            {refund.payment
                              ? paymentReference(refund.payment)
                              : `Payment #${refund.payment_id}`}
                          </td>
                          <td>
                            <div>{refund.reason}</div>
                            {refund.status === 'rejected' && refund.rejection_reason && (
                              <div className="text-sm text-neutral-500">
                                School: {refund.rejection_reason}
                              </div>
                            )}
                            {refund.status === 'failed' && refund.failure_reason && (
                              <div className="text-sm text-neutral-500">
                                {refund.failure_reason}
                              </div>
                            )}
                            {meta.hint && (
                              <div className="text-sm text-neutral-500">{meta.hint}</div>
                            )}
                          </td>
                          <td>{formatDate(refund.created_at)}</td>
                          <td>
                            <Badge variant={meta.variant}>{meta.label}</Badge>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Receipts</CardTitle>
          </CardHeader>
          <CardContent>
            {receipts === null && !receiptsError && (
              <LoadingState label="Loading your receipts…" />
            )}
            {receiptsError && (
              <ErrorState message={receiptsError} onRetry={retryAll} />
            )}
            {receipts !== null && receipts.length === 0 && (
              <EmptyState
                title="No receipts yet"
                description="A receipt is issued for each successful payment and will appear here."
              />
            )}
            {receipts !== null && receipts.length > 0 && (
              <div className="table-wrapper">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Receipt number</th>
                      <th>Amount</th>
                      <th>Issued</th>
                      <th>Invoice</th>
                      <th>Payment reference</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {receipts.map((receipt) => (
                      <tr key={receipt.id}>
                        <td className="font-medium text-neutral-900">
                          {receipt.receipt_number}
                        </td>
                        <td>{formatMoney(receipt.amount)}</td>
                        <td>{formatDate(receipt.issued_at ?? receipt.created_at)}</td>
                        <td>{receipt.invoice ? `#${receipt.invoice.id}` : '—'}</td>
                        <td className="break-all">
                          {receipt.payment?.gateway_reference ??
                            receipt.payment?.reference ??
                            `Payment #${receipt.payment_id}`}
                        </td>
                        <td>
                          {receipt.voided_at ? (
                            <span>
                              <Badge variant="error">Void</Badge>
                              {receipt.void_reason && (
                                <div className="text-sm text-neutral-500">
                                  {receipt.void_reason}
                                </div>
                              )}
                            </span>
                          ) : receipt.refund_note ? (
                            <span className="text-sm">{receipt.refund_note}</span>
                          ) : (
                            <Badge variant="success">Valid</Badge>
                          )}
                        </td>
                        <td>
                          <Link
                            href={`/parent/receipts/${receipt.id}`}
                            className="text-sm font-medium text-primary-600 hover:underline"
                          >
                            Print
                          </Link>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </CardContent>
        </Card>
      </div>

      <Modal
        isOpen={refundTarget !== null}
        onClose={() => setRefundTarget(null)}
        title="Request a refund"
      >
        {refundTarget && (
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              Payment {paymentReference(refundTarget)} ·{' '}
              {formatMoney(refundTarget.amount, refundTarget.currency)} via{' '}
              {gatewayLabel(refundTarget.gateway)}. You can request up to{' '}
              <strong>{formatMoney(refundableOf(refundTarget))}</strong> — amounts
              already requested or refunded are excluded. The school reviews every
              request before money is returned.
            </p>
            {refundFormError && <Alert variant="error">{refundFormError}</Alert>}
            <Input
              id="refund-amount"
              label="Refund amount (₦)"
              type="number"
              min="0"
              step="0.01"
              max={refundableOf(refundTarget)}
              value={refundAmount}
              onChange={(e) => setRefundAmount(e.target.value)}
            />
            <Textarea
              id="refund-reason"
              label="Reason"
              placeholder="Why are you requesting this refund?"
              value={refundReason}
              onChange={(e) => setRefundReason(e.target.value)}
            />
            <div className="flex flex-wrap gap-2">
              <Button onClick={() => void submitRefundRequest()} isLoading={refundSubmitting}>
                Submit request
              </Button>
              <Button
                variant="outline"
                onClick={() => setRefundTarget(null)}
                disabled={refundSubmitting}
              >
                Cancel
              </Button>
            </div>
          </div>
        )}
      </Modal>
    </ParentLayout>
  );
}
