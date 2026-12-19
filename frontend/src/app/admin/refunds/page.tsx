'use client';

import { useCallback, useEffect, useState } from 'react';
import { AdminLayout } from '@/components/layout';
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
  Select,
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { settingsService } from '@/lib/api/settings';
import {
  refundsService,
  refundStatusMeta,
  type Refund,
  type RefundStatus,
} from '@/lib/api/refunds';
import { formatDate, formatMoney } from '@/lib/utils/money';
import {
  ErrorState,
  LoadingState,
  Pagination,
  gatewayLabel,
  paymentReference,
} from '@/features/payments/ui';
import type { PaymentGateway } from '@/types';

const PAGE_SIZE = 20;

const STATUS_OPTIONS: { value: RefundStatus; label: string }[] = [
  { value: 'requested', label: 'Awaiting review' },
  { value: 'approved', label: 'Approved' },
  { value: 'processing', label: 'Processing' },
  { value: 'processed', label: 'Refunded' },
  { value: 'rejected', label: 'Rejected' },
  { value: 'failed', label: 'Failed' },
];

export default function AdminRefundsPage() {
  const [refunds, setRefunds] = useState<Refund[] | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const [statusFilter, setStatusFilter] = useState('');
  const [gatewayFilter, setGatewayFilter] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [notice, setNotice] = useState('');
  const [actionError, setActionError] = useState('');
  const [busyId, setBusyId] = useState<number | null>(null);
  // Refund gate (backend REFUNDS_ENABLED, default off): fail closed —
  // create/approve/retry stay hidden until settings confirm refunds
  // are enabled. Queue, reject, refresh, and mismatch resolution
  // (truth recording for already-issued refunds) always show.
  const [refundsEnabled, setRefundsEnabled] = useState(false);

  useEffect(() => {
    settingsService
      .school()
      .then((settings) => setRefundsEnabled(settings.refunds_enabled === true))
      .catch(() => setRefundsEnabled(false));
  }, []);

  // Amount-mismatch resolution modal
  const [mismatchTarget, setMismatchTarget] = useState<{
    refund: Refund;
    resolution: 'accept_gateway_amount' | 'mark_failed' | 'manual_confirm_processed';
  } | null>(null);
  const [proofConfirmed, setProofConfirmed] = useState(false);
  const [proofReference, setProofReference] = useState('');
  const [manualGatewayAmount, setManualGatewayAmount] = useState('');
  const [mismatchError, setMismatchError] = useState('');

  // Reject modal
  const [rejectTarget, setRejectTarget] = useState<Refund | null>(null);
  const [rejectReason, setRejectReason] = useState('');
  const [rejectError, setRejectError] = useState('');

  // Admin-initiated refund form
  const [initPaymentId, setInitPaymentId] = useState('');
  const [initAmount, setInitAmount] = useState('');
  const [initReason, setInitReason] = useState('');
  const [initSubmitting, setInitSubmitting] = useState(false);
  const [initError, setInitError] = useState('');

  const load = useCallback(
    async (targetPage: number, status: string, gateway: string) => {
      try {
        const result = await refundsService.getAdminRefunds({
          page: targetPage,
          per_page: PAGE_SIZE,
          ...(status ? { status: status as RefundStatus } : {}),
          ...(gateway ? { gateway: gateway as PaymentGateway } : {}),
        });
        setRefunds(result.items);
        setLastPage(result.lastPage);
        setTotal(result.total);
        setPage(result.currentPage ?? targetPage);
      } catch (err) {
        setRefunds(null);
        setError(parseApiError(err, 'Could not load refunds.').message);
      } finally {
        setLoading(false);
      }
    },
    []
  );

  useEffect(() => {
    const run = async () => {
      await load(1, '', '');
    };
    void run();
  }, [load]);

  const reload = useCallback(async () => {
    await load(page, statusFilter, gatewayFilter);
  }, [load, page, statusFilter, gatewayFilter]);

  const runAction = async (
    refund: Refund,
    action: () => Promise<{ refund: Refund; warning?: string }>,
    successMessage: (updated: Refund) => string
  ) => {
    setBusyId(refund.id);
    setNotice('');
    setActionError('');
    try {
      const { refund: updated, warning } = await action();
      if (warning) {
        setActionError(warning);
      } else {
        setNotice(successMessage(updated));
      }
      await reload();
    } catch (err) {
      setActionError(parseApiError(err, 'Could not update this refund.').message);
    } finally {
      setBusyId(null);
    }
  };

  // Truthful outcome wording: only `processed` is refunded money;
  // `processing` is sent-but-unconfirmed, `approved` is not yet sent.
  const outcomeMessage = (updated: Refund, verb: string) =>
    updated.status === 'processed'
      ? `Refund #${updated.id} confirmed by the gateway — invoice and receipt updated.`
      : updated.status === 'processing'
        ? `Refund #${updated.id} ${verb} to the gateway and is processing. It is not refunded until the gateway confirms.`
        : `Refund #${updated.id} status: ${refundStatusMeta(updated.status).label}. It is not refunded until it shows Refunded.`;

  const approve = (refund: Refund) =>
    runAction(
      refund,
      () => refundsService.approveRefund(refund.id),
      (updated) => outcomeMessage(updated, 'sent')
    );

  const retry = (refund: Refund) =>
    runAction(
      refund,
      () => refundsService.retryRefund(refund.id),
      (updated) => outcomeMessage(updated, 're-sent')
    );

  const refresh = (refund: Refund) =>
    runAction(
      refund,
      () => refundsService.refreshRefund(refund.id),
      (updated) => `Refund #${updated.id} status: ${refundStatusMeta(updated.status).label}.`
    );

  const openMismatch = (
    refund: Refund,
    resolution:
      | 'accept_gateway_amount'
      | 'mark_failed'
      | 'manual_confirm_processed'
  ) => {
    setMismatchTarget({ refund, resolution });
    setProofConfirmed(false);
    setProofReference('');
    setManualGatewayAmount('');
    setMismatchError('');
  };

  const submitMismatch = async () => {
    if (!mismatchTarget) return;
    const { refund, resolution } = mismatchTarget;
    if (resolution === 'manual_confirm_processed') {
      if (!proofConfirmed || proofReference.trim().length < 3) {
        setMismatchError(
          'Manual confirmation requires proof checked in the gateway dashboard and its proof reference.'
        );
        return;
      }
      const amt =
        manualGatewayAmount.trim() === ''
          ? undefined
          : Number(manualGatewayAmount);
      if (amt !== undefined && (!Number.isFinite(amt) || amt <= 0)) {
        setMismatchError('Gateway amount must be greater than zero, or blank.');
        return;
      }
    }
    if (
      resolution === 'mark_failed' &&
      (!proofConfirmed || proofReference.trim().length < 3)
    ) {
      setMismatchError(
        'Marking failed requires proof from the gateway that no money was refunded, and its proof reference.'
      );
      return;
    }
    setBusyId(refund.id);
    setMismatchError('');
    setNotice('');
    setActionError('');
    try {
      const updated = await refundsService.resolveMismatch(
        refund.id,
        resolution,
        resolution !== 'accept_gateway_amount' ? proofConfirmed : undefined,
        resolution !== 'accept_gateway_amount'
          ? proofReference.trim()
          : undefined,
        // Pinned to the gateway amount where known: only send a
        // manual figure when the gateway amount is unknown.
        resolution === 'manual_confirm_processed' &&
          refund.gateway_amount == null &&
          manualGatewayAmount.trim() !== ''
          ? Number(manualGatewayAmount)
          : undefined,
        resolution === 'accept_gateway_amount' &&
          refund.gateway_amount != null
          ? Number(refund.gateway_amount)
          : undefined
      );
      setMismatchTarget(null);
      setNotice(
        resolution === 'manual_confirm_processed'
          ? `Refund #${updated.id} manually confirmed processed from gateway proof. Status: ${refundStatusMeta(updated.status).label}.`
          : resolution === 'accept_gateway_amount'
            ? `Refund #${updated.id} settled at the gateway amount ${formatMoney(updated.gateway_amount ?? updated.amount, updated.currency)} (requested ${formatMoney(refund.amount, refund.currency)}). Status: ${refundStatusMeta(updated.status).label}.`
            : `Refund #${updated.id} marked failed — no refund recorded for it. If the parent is still owed money, create a new refund. Status: ${refundStatusMeta(updated.status).label}.`
      );
      await reload();
    } catch (err) {
      setMismatchError(
        parseApiError(err, 'Could not resolve this refund mismatch.').message
      );
    } finally {
      setBusyId(null);
    }
  };

  const submitReject = async () => {
    if (!rejectTarget) return;
    if (rejectReason.trim().length < 3) {
      setRejectError('A rejection reason is required — the parent sees it.');
      return;
    }
    setBusyId(rejectTarget.id);
    setRejectError('');
    try {
      await refundsService.rejectRefund(rejectTarget.id, rejectReason.trim());
      setRejectTarget(null);
      setRejectReason('');
      setNotice(`Refund #${rejectTarget.id} rejected.`);
      await reload();
    } catch (err) {
      setRejectError(parseApiError(err, 'Could not reject this refund.').message);
    } finally {
      setBusyId(null);
    }
  };

  const submitInitiate = async () => {
    const paymentId = Number(initPaymentId);
    if (!Number.isInteger(paymentId) || paymentId <= 0) {
      setInitError('Enter the numeric payment ID (see the Payments page).');
      return;
    }
    if (initReason.trim().length < 3) {
      setInitError('A reason is required.');
      return;
    }
    const amount = initAmount.trim() === '' ? undefined : Number(initAmount);
    if (amount !== undefined && (!Number.isFinite(amount) || amount <= 0)) {
      setInitError('Amount must be greater than zero, or left blank for the full refundable balance.');
      return;
    }

    setInitSubmitting(true);
    setInitError('');
    setNotice('');
    setActionError('');
    try {
      const created = await refundsService.initiateRefund({
        payment_id: paymentId,
        amount,
        reason: initReason.trim(),
      });
      setInitPaymentId('');
      setInitAmount('');
      setInitReason('');
      setNotice(
        `Refund #${created.id} created as Awaiting review. Approve it below to send it to the gateway.`
      );
      setStatusFilter('');
      setGatewayFilter('');
      await load(1, '', '');
    } catch (err) {
      setInitError(parseApiError(err, 'Could not create the refund.').message);
    } finally {
      setInitSubmitting(false);
    }
  };

  const hasFilters = statusFilter !== '' || gatewayFilter !== '';

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Refunds"
          subtitle="Parent refund requests and gateway refunds. Processing means sent to the gateway, not yet confirmed — only Refunded has moved money and updated the invoice."
        />

        {notice && <Alert variant="success">{notice}</Alert>}
        {actionError && <Alert variant="error">{actionError}</Alert>}

        {!refundsEnabled && (
          <Alert variant="info">
            Refunds are currently disabled (REFUNDS_ENABLED is off).
            Creating, approving, and retrying refunds is unavailable;
            the queue below is read-only apart from reject, refresh,
            and mismatch resolution for refunds already issued. See
            DEPLOYMENT.md §7 for the enablement checklist.
          </Alert>
        )}

        <Card>
          <CardHeader>
            <CardTitle>Refund queue</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="mb-4 grid gap-3 sm:grid-cols-2">
              <Select
                id="refund-status-filter"
                label="Status"
                placeholder="All statuses"
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setError('');
                  setLoading(true);
                  void load(1, e.target.value, gatewayFilter);
                }}
                options={STATUS_OPTIONS}
              />
              <Select
                id="refund-gateway-filter"
                label="Gateway"
                placeholder="All gateways"
                value={gatewayFilter}
                onChange={(e) => {
                  setGatewayFilter(e.target.value);
                  setError('');
                  setLoading(true);
                  void load(1, statusFilter, e.target.value);
                }}
                options={[
                  { value: 'paystack', label: 'Paystack' },
                  { value: 'flutterwave', label: 'Flutterwave' },
                ]}
              />
            </div>

            {!error && (refunds === null || (loading && refunds.length === 0)) && (
              <LoadingState label="Loading refunds…" />
            )}
            {error && (
              <ErrorState
                message={error}
                onRetry={() => {
                  setError('');
                  setLoading(true);
                  void load(page, statusFilter, gatewayFilter);
                }}
              />
            )}
            {refunds !== null && refunds.length === 0 && !loading && (
              <EmptyState
                title="No refunds found"
                description={
                  hasFilters
                    ? 'No refunds match the current filters.'
                    : 'Refund requests from parents will appear here for review.'
                }
              />
            )}
            {refunds !== null && refunds.length > 0 && (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Amount</th>
                        <th>Payment</th>
                        <th>Requested by</th>
                        <th>Reason</th>
                        <th>Status</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {refunds.map((refund) => {
                        const meta = refundStatusMeta(refund.status);
                        const busy = busyId === refund.id;
                        return (
                          <tr key={refund.id}>
                            <td className="font-medium text-neutral-900">
                              {formatMoney(refund.amount, refund.currency)}
                              <div className="text-sm font-normal text-neutral-500">
                                {gatewayLabel(refund.gateway)} · {formatDate(refund.created_at)}
                              </div>
                              {refund.credited_amount != null &&
                                Number(refund.credited_amount) !==
                                  Number(refund.amount) && (
                                  <div className="text-sm font-normal text-neutral-500">
                                    {formatMoney(refund.credited_amount, refund.currency)}{' '}
                                    of this reduced the invoice credit; the
                                    rest returned excess overpayment.
                                  </div>
                                )}
                              {refund.amount_mismatch && (
                                <div
                                  className="mt-2 rounded-md border border-amber-300 bg-amber-50 p-2 text-sm font-normal text-amber-900"
                                  role="alert"
                                >
                                  Amount mismatch: gateway refunded{' '}
                                  {refund.gateway_amount != null
                                    ? formatMoney(refund.gateway_amount, refund.currency)
                                    : 'a different amount'}
                                  , requested{' '}
                                  {formatMoney(refund.amount, refund.currency)}.
                                  Unresolved — accept the gateway amount, or
                                  mark failed with proof no money moved.
                                </div>
                              )}
                              {refund.pending_amount_mismatch && (
                                <div
                                  className="mt-2 rounded-md border border-blue-300 bg-blue-50 p-2 text-sm font-normal text-blue-900"
                                  role="alert"
                                >
                                  Pending amount difference: gateway signalled{' '}
                                  {refund.gateway_amount != null
                                    ? formatMoney(refund.gateway_amount, refund.currency)
                                    : 'a different amount'}{' '}
                                  but has not confirmed processing. It cannot
                                  be accepted or settled until the gateway
                                  confirms; the amount stays reserved.
                                </div>
                              )}
                              {!refund.amount_mismatch && refund.resolution && (
                                <div className="mt-1 text-sm font-normal text-neutral-500">
                                  Mismatch resolved:{' '}
                                  {refund.resolution === 'accept_gateway_amount'
                                    ? `accepted gateway amount${
                                        refund.gateway_amount != null
                                          ? ` (${formatMoney(refund.gateway_amount, refund.currency)})`
                                          : ''
                                      }`
                                    : refund.resolution === 'mark_failed'
                                      ? 'marked failed'
                                      : refund.resolution}
                                </div>
                              )}
                            </td>
                            <td className="break-all">
                              {refund.payment
                                ? paymentReference(refund.payment)
                                : `Payment #${refund.payment_id}`}
                              {refund.invoice_id && (
                                <div className="text-sm text-neutral-500">
                                  Invoice #{refund.invoice_id}
                                </div>
                              )}
                            </td>
                            <td>
                              {refund.requested_by_user
                                ? `${refund.requested_by_user.name} (${refund.requested_by_user.role})`
                                : refund.requested_by
                                  ? `User #${refund.requested_by}`
                                  : 'System (automatic)'}
                            </td>
                            <td>
                              <div>{refund.reason}</div>
                              {refund.status === 'rejected' && refund.rejection_reason && (
                                <div className="text-sm text-neutral-500">
                                  Rejected: {refund.rejection_reason}
                                </div>
                              )}
                              {refund.failure_reason && (
                                <div className="text-sm text-neutral-500">
                                  {refund.failure_reason}
                                </div>
                              )}
                              {refund.attempts > 1 && (
                                <div className="text-sm text-neutral-500">
                                  Gateway attempts: {refund.attempts}
                                </div>
                              )}
                            </td>
                            <td>
                              <Badge variant={meta.variant}>{meta.label}</Badge>
                              {meta.hint && (
                                <div className="mt-1 text-sm text-neutral-500">
                                  {meta.hint}
                                </div>
                              )}
                              {refund.amount_mismatch && (
                                <div className="mt-1">
                                  <Badge variant="warning">Amount mismatch</Badge>
                                </div>
                              )}
                              {refund.pending_amount_mismatch && (
                                <div className="mt-1">
                                  <Badge variant="primary">
                                    Pending amount difference
                                  </Badge>
                                </div>
                              )}
                            </td>
                            <td>
                              <div className="flex flex-wrap gap-2">
                                {refund.status === 'requested' && (
                                  <>
                                    {refundsEnabled && (
                                      <Button
                                        size="sm"
                                        disabled={busy}
                                        isLoading={busy}
                                        onClick={() => void approve(refund)}
                                      >
                                        Approve
                                      </Button>
                                    )}
                                    <Button
                                      variant="outline"
                                      size="sm"
                                      disabled={busy}
                                      onClick={() => {
                                        setRejectTarget(refund);
                                        setRejectReason('');
                                        setRejectError('');
                                      }}
                                    >
                                      Reject
                                    </Button>
                                  </>
                                )}
                                {/* Approved-but-unsent and failed refunds can
                                    be (re-)sent; an unresolved amount
                                    mismatch must be settled first. */}
                                {refundsEnabled &&
                                  (refund.status === 'approved' ||
                                    refund.status === 'failed') &&
                                  !refund.amount_mismatch && (
                                    <Button
                                      size="sm"
                                      disabled={busy}
                                      isLoading={busy}
                                      onClick={() => void retry(refund)}
                                    >
                                      Retry
                                    </Button>
                                  )}
                                {refund.amount_mismatch && (
                                  <>
                                    <Button
                                      size="sm"
                                      disabled={busy}
                                      onClick={() =>
                                        openMismatch(refund, 'accept_gateway_amount')
                                      }
                                    >
                                      Accept gateway amount
                                    </Button>
                                    <Button
                                      variant="outline"
                                      size="sm"
                                      disabled={busy}
                                      onClick={() =>
                                        openMismatch(refund, 'mark_failed')
                                      }
                                    >
                                      {refund.post_settlement_correction
                                        ? 'Dismiss correction'
                                        : 'Mark failed'}
                                    </Button>
                                  </>
                                )}
                                {(refund.status === 'approved' ||
                                  refund.status === 'processing' ||
                                  refund.status === 'failed') && (
                                  <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={busy}
                                    onClick={() => void refresh(refund)}
                                  >
                                    Refresh status
                                  </Button>
                                )}
                                {refund.status === 'processing' &&
                                  !refund.gateway_refund_reference &&
                                  !refund.issuance_claim_active && (
                                    <Button
                                      variant="outline"
                                      size="sm"
                                      disabled={busy}
                                      onClick={() =>
                                        openMismatch(
                                          refund,
                                          'manual_confirm_processed'
                                        )
                                      }
                                    >
                                      Confirm from gateway proof
                                    </Button>
                                  )}
                              </div>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
                <Pagination
                  currentPage={page}
                  lastPage={lastPage}
                  total={total}
                  disabled={loading}
                  onPageChange={(target) => {
                    setLoading(true);
                    void load(target, statusFilter, gatewayFilter);
                  }}
                />
              </>
            )}
          </CardContent>
        </Card>

        {refundsEnabled && (
        <Card>
          <CardHeader>
            <CardTitle>Initiate a refund</CardTitle>
          </CardHeader>
          <CardContent>
            <p className="mb-4 text-sm text-neutral-600">
              Create a refund against a successful payment (for example after agreeing
              one with a parent offline). It enters the queue as Awaiting review under
              the same caps as a parent request; approve it above to send it to the
              gateway.
            </p>
            {initError && (
              <div className="mb-4">
                <Alert variant="error">{initError}</Alert>
              </div>
            )}
            <div className="grid gap-4 sm:grid-cols-2">
              <Input
                id="init-payment-id"
                label="Payment ID"
                type="number"
                min="1"
                step="1"
                value={initPaymentId}
                onChange={(e) => setInitPaymentId(e.target.value)}
                helperText="Numeric ID from the Payments page."
              />
              <Input
                id="init-amount"
                label="Amount (₦, optional)"
                type="number"
                min="0"
                step="0.01"
                value={initAmount}
                onChange={(e) => setInitAmount(e.target.value)}
                helperText="Leave blank for the full refundable balance."
              />
            </div>
            <div className="mt-4">
              <Textarea
                id="init-reason"
                label="Reason"
                placeholder="Why is this refund being issued?"
                value={initReason}
                onChange={(e) => setInitReason(e.target.value)}
              />
            </div>
            <div className="mt-4">
              <Button onClick={() => void submitInitiate()} isLoading={initSubmitting}>
                Create refund request
              </Button>
            </div>
          </CardContent>
        </Card>
        )}
      </div>

      <Modal
        isOpen={mismatchTarget !== null}
        onClose={() => setMismatchTarget(null)}
        title={
          mismatchTarget?.resolution === 'mark_failed'
            ? 'Mark refund failed'
            : mismatchTarget?.resolution === 'manual_confirm_processed'
              ? 'Confirm refund from gateway proof'
              : 'Accept gateway amount'
        }
      >
        {mismatchTarget && (
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              Refund #{mismatchTarget.refund.id}: requested{' '}
              {formatMoney(
                mismatchTarget.refund.amount,
                mismatchTarget.refund.currency
              )}
              , gateway refunded{' '}
              {mismatchTarget.refund.gateway_amount != null
                ? formatMoney(
                    mismatchTarget.refund.gateway_amount,
                    mismatchTarget.refund.currency
                  )
                : 'a different amount'}
              .
            </p>
            {mismatchTarget.resolution === 'manual_confirm_processed' ? (
              <>
                <p className="text-sm text-neutral-600">
                  Use only when the gateway dashboard shows this refund
                  processed but no gateway reference was stored. This
                  settles accounting as processed and is audit-logged
                  with your proof reference.
                </p>
                <label className="flex items-start gap-2 text-sm text-neutral-700">
                  <input
                    type="checkbox"
                    className="mt-0.5 rounded border-neutral-300"
                    checked={proofConfirmed}
                    onChange={(e) => setProofConfirmed(e.target.checked)}
                  />
                  <span>
                    I verified in the gateway dashboard that this refund
                    was processed and money was returned.
                  </span>
                </label>
                <Input
                  id="proof-reference"
                  label="Proof reference (gateway refund/transaction ID)"
                  value={proofReference}
                  onChange={(e) => setProofReference(e.target.value)}
                />
                {mismatchTarget.refund.gateway_amount != null ? (
                  <p className="text-sm text-neutral-600">
                    Pinned to the gateway amount{' '}
                    {formatMoney(
                      mismatchTarget.refund.gateway_amount,
                      mismatchTarget.refund.currency
                    )}
                    ; it cannot be confirmed at a different figure.
                  </p>
                ) : (
                  <Input
                    id="manual-gateway-amount"
                    label="Gateway amount (₦, optional)"
                    type="number"
                    min="0"
                    step="0.01"
                    value={manualGatewayAmount}
                    onChange={(e) => setManualGatewayAmount(e.target.value)}
                    helperText="Leave blank if the gateway refunded the requested amount."
                  />
                )}
              </>
            ) : mismatchTarget.resolution === 'accept_gateway_amount' ? (
              <p className="text-sm text-neutral-600">
                This settles the refund at the gateway amount: that amount
                is recorded as refunded and the invoice/receipt accounting
                follows it. The difference from the requested amount is
                not refunded by this action.
              </p>
            ) : (
              <>
                <p className="text-sm text-neutral-600">
                  This records that no refund happened and closes the
                  mismatch as failed. Only do this when the gateway shows
                  no refund was paid out — if money did move, accept the
                  gateway amount instead.
                </p>
                <label className="flex items-start gap-2 text-sm text-neutral-700">
                  <input
                    type="checkbox"
                    className="mt-0.5 rounded border-neutral-300"
                    checked={proofConfirmed}
                    onChange={(e) => setProofConfirmed(e.target.checked)}
                  />
                  <span>
                    I have proof from the gateway (e.g. its dashboard or
                    transaction record) that no money was refunded for
                    this refund.
                  </span>
                </label>
                <Input
                  id="mark-failed-proof-reference"
                  label="Proof reference (gateway dashboard/transaction ID)"
                  value={proofReference}
                  onChange={(e) => setProofReference(e.target.value)}
                />
              </>
            )}
            {mismatchError && <Alert variant="error">{mismatchError}</Alert>}
            <div className="flex flex-wrap gap-2">
              <Button
                variant={
                  mismatchTarget.resolution === 'mark_failed'
                    ? 'danger'
                    : 'primary'
                }
                disabled={
                  (mismatchTarget.resolution === 'mark_failed' &&
                    (!proofConfirmed ||
                      proofReference.trim().length < 3)) ||
                  (mismatchTarget.resolution ===
                    'manual_confirm_processed' &&
                    (!proofConfirmed || proofReference.trim().length < 3))
                }
                onClick={() => void submitMismatch()}
                isLoading={busyId === mismatchTarget.refund.id}
              >
                {mismatchTarget.resolution === 'mark_failed'
                  ? 'Mark failed'
                  : mismatchTarget.resolution ===
                      'manual_confirm_processed'
                    ? 'Confirm processed'
                    : 'Accept gateway amount'}
              </Button>
              <Button variant="outline" onClick={() => setMismatchTarget(null)}>
                Cancel
              </Button>
            </div>
          </div>
        )}
      </Modal>

      <Modal
        isOpen={rejectTarget !== null}
        onClose={() => setRejectTarget(null)}
        title="Reject refund request"
      >
        {rejectTarget && (
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              Reject the {formatMoney(rejectTarget.amount, rejectTarget.currency)} refund
              request? The parent sees your reason, and the reserved amount becomes
              refundable again.
            </p>
            {rejectError && <Alert variant="error">{rejectError}</Alert>}
            <Textarea
              id="reject-reason"
              label="Reason (shown to the parent)"
              value={rejectReason}
              onChange={(e) => setRejectReason(e.target.value)}
            />
            <div className="flex flex-wrap gap-2">
              <Button
                variant="danger"
                onClick={() => void submitReject()}
                isLoading={busyId === rejectTarget.id}
              >
                Reject refund
              </Button>
              <Button variant="outline" onClick={() => setRejectTarget(null)}>
                Cancel
              </Button>
            </div>
          </div>
        )}
      </Modal>
    </AdminLayout>
  );
}
