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
  Modal,
  Select,
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  paymentsService,
  type PaymentReconciliation,
  type ReconciliationResolveAction,
} from '@/lib/api/payments';
import { formatDate, formatMoney } from '@/lib/utils/money';
import {
  ErrorState,
  LoadingState,
  Pagination,
  PaymentStatusBadge,
  gatewayLabel,
  paymentReference,
} from '@/features/payments/ui';
import type { Payment } from '@/types';
import type { PaymentWithRefunds } from '@/lib/api/refunds';

const PAGE_SIZE = 20;

/** Reconciliation flag label, when the backend exposes flag fields. */
function paymentFlag(payment: PaymentWithRefunds): string | null {
  const overpaid =
    payment.overpayment_amount != null &&
    Number(payment.overpayment_amount) > 0;
  if (overpaid) {
    return `Overpaid by ${formatMoney(payment.overpayment_amount, payment.currency)}`;
  }
  const flag = payment.reconciliation_flag ?? payment.reconciliation_status;
  if (flag && !['ok', 'matched', 'reconciled'].includes(flag.toLowerCase())) {
    return `Reconciliation: ${flag.replace(/_/g, ' ')}`;
  }
  if (payment.flagged || payment.mismatch) return 'Flagged for review';
  return null;
}

/**
 * Credited-to-invoice subtext, only when the backend exposes
 * credited_amount and it differs from the amount taken (overpayment).
 * Never inferred from amount/overpayment_amount.
 */
function creditedLabel(payment: PaymentWithRefunds): string | null {
  if (payment.credited_amount == null) return null;
  if (Number(payment.credited_amount) === Number(payment.amount)) return null;
  return `Credited ${formatMoney(payment.credited_amount, payment.currency)} to invoice`;
}

const RESOLVED_STATUS =
  /resolv|credit|refund|dismiss|closed|complete|settled/i;

function reconciliationResolved(record: PaymentReconciliation): boolean {
  return Boolean(record.resolution) || RESOLVED_STATUS.test(record.status);
}

/** Refund-out discrepancies: money already left the gateway, so the
 *  exits are adjust accounting to gateway truth or dismiss — never
 *  credit/create-refund as if it were new money in. */
const REFUND_DISCREPANCY_REASONS = [
  'refund_amount_correction',
  'duplicate_gateway_refund',
  'unclaimed_gateway_refund',
  'processed_after_failed',
  'refund_signal_after_processed',
];

function isRefundDiscrepancy(record: PaymentReconciliation): boolean {
  return REFUND_DISCREPANCY_REASONS.includes(record.reason ?? '');
}

/** Gateway refunded more than the payment: a receivable to recover
 *  or write off — dismiss is the only exit. */
function isExcessReceivable(record: PaymentReconciliation): boolean {
  return record.reason === 'refund_excess_receivable';
}

function reconciliationStatusLabel(record: PaymentReconciliation): string {
  const raw = record.resolution
    ? `${record.status} (${record.resolution})`
    : record.status;
  return raw.replace(/_/g, ' ');
}

export default function AdminPaymentsPage() {
  const [payments, setPayments] = useState<PaymentWithRefunds[] | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const [statusFilter, setStatusFilter] = useState('');
  const [gatewayFilter, setGatewayFilter] = useState('');
  const [flaggedOnly, setFlaggedOnly] = useState(false);
  const [reconciliations, setReconciliations] = useState<
    PaymentReconciliation[] | null
  >(null);
  const [reconciliationsError, setReconciliationsError] = useState('');
  const [reconciliationsLoading, setReconciliationsLoading] = useState(false);
  const [reconciliationNotice, setReconciliationNotice] = useState('');
  const [reconciliationWarning, setReconciliationWarning] = useState('');
  // Resolve confirmation modal (credit / create refund / dismiss)
  const [resolveTarget, setResolveTarget] = useState<{
    record: PaymentReconciliation;
    action: ReconciliationResolveAction;
  } | null>(null);
  const [resolveReason, setResolveReason] = useState('');
  const [resolveError, setResolveError] = useState('');
  const [resolveBusy, setResolveBusy] = useState(false);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  const load = useCallback(
    async (
      targetPage: number,
      status: string,
      gateway: string,
      flagged: boolean
    ) => {
      try {
        const result = await paymentsService.getAdminPayments({
          page: targetPage,
          per_page: PAGE_SIZE,
          ...(status ? { status: status as Payment['status'] } : {}),
          ...(gateway
            ? { gateway: gateway as Payment['gateway'] }
            : {}),
          ...(flagged ? { flagged: true } : {}),
        });
        setPayments(result.items as PaymentWithRefunds[]);
        setLastPage(result.lastPage);
        setTotal(result.total);
        setPage(result.currentPage ?? targetPage);
      } catch (err) {
        setPayments(null);
        setError(parseApiError(err, 'Could not load payments.').message);
      } finally {
        setLoading(false);
      }
    },
    []
  );

  const loadReconciliations = useCallback(async () => {
    setReconciliationsLoading(true);
    setReconciliationsError('');
    try {
      const result = await paymentsService.getPaymentReconciliations({
        per_page: PAGE_SIZE,
      });
      setReconciliations(result.items);
    } catch (err) {
      setReconciliations(null);
      setReconciliationsError(
        parseApiError(err, 'Could not load payment reconciliations.').message
      );
    } finally {
      setReconciliationsLoading(false);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await Promise.all([load(1, '', '', false), loadReconciliations()]);
    };
    void run();
  }, [load, loadReconciliations]);

  const openResolve = (
    record: PaymentReconciliation,
    action: ReconciliationResolveAction
  ) => {
    setResolveTarget({ record, action });
    setResolveReason('');
    setResolveError('');
    setReconciliationNotice('');
    setReconciliationWarning('');
  };

  const submitResolve = async () => {
    if (!resolveTarget || resolveBusy) return;
    const { record, action } = resolveTarget;
    if (action === 'dismiss' && resolveReason.trim().length < 3) {
      setResolveError(
        'A reason is required to dismiss a reconciliation — say why no credit or refund is due.'
      );
      return;
    }
    setResolveBusy(true);
    setResolveError('');
    try {
      const updated = await paymentsService.resolvePaymentReconciliation(
        record.id,
        action,
        resolveReason,
        { amount: record.amount, gatewayStatus: record.gateway_status }
      );
      setResolveTarget(null);
      setResolveReason('');
      setReconciliationNotice(
        action === 'credit'
          ? `Reconciliation #${updated.id} credited (${reconciliationStatusLabel(updated)}). The payments list below has been refreshed.`
          : action === 'refund'
            ? `Reconciliation #${updated.id} resolved (${reconciliationStatusLabel(updated)}): a refund request was created. Money is not returned until that refund is approved on the Refunds page and confirmed by the gateway.`
            : action === 'adjust'
              ? record.possible_duplicate
                ? `Reconciliation #${updated.id} adjusted by the delta only (${reconciliationStatusLabel(updated)}): the signal was the already-accounted entry re-reported, so accounting moved by the difference, not the full amount.`
                : `Reconciliation #${updated.id} adjusted (${reconciliationStatusLabel(updated)}): accounting now matches the gateway refund total.`
              : action === 'adjust_distinct'
                ? `Reconciliation #${updated.id} confirmed as distinct money and adjusted in full (${reconciliationStatusLabel(updated)}).`
                : record.possible_duplicate
                  ? `Reconciliation #${updated.id} merged (${reconciliationStatusLabel(updated)}): same money as the accounted entry, accounting unchanged.`
                  : `Reconciliation #${updated.id} dismissed (${reconciliationStatusLabel(updated)}). No invoice was credited and no refund was created.`
      );
      // Credit/refund change payment + invoice state too — refresh both.
      await Promise.all([
        loadReconciliations(),
        load(page, statusFilter, gatewayFilter, flaggedOnly),
      ]);
    } catch (err) {
      const parsed = parseApiError(
        err,
        'Could not resolve this reconciliation.'
      );
      if (parsed.status === 409) {
        // Already resolved (e.g. by another admin): close, refresh, say so.
        setResolveTarget(null);
        setResolveReason('');
        setReconciliationWarning(
          `Reconciliation #${record.id} was already resolved, so nothing was changed. The list has been refreshed.`
        );
        await Promise.all([
          loadReconciliations(),
          load(page, statusFilter, gatewayFilter, flaggedOnly),
        ]);
      } else {
        // Keep the modal open with the server's reason; nothing resolved.
        setResolveError(parsed.message);
      }
    } finally {
      setResolveBusy(false);
    }
  };

  const hasFilters = statusFilter !== '' || gatewayFilter !== '' || flaggedOnly;

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Payments"
          subtitle="Payment records across Paystack and Flutterwave. Refund requests are reviewed on the Refunds page."
        />

        <Card>
          <CardContent>
            <div className="mb-4 grid gap-3 sm:grid-cols-2">
              <Select
                id="payment-status-filter"
                label="Status"
                placeholder="All statuses"
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setError('');
                  setLoading(true);
                  void load(1, e.target.value, gatewayFilter, flaggedOnly);
                }}
                options={[
                  { value: 'pending', label: 'Pending' },
                  { value: 'successful', label: 'Successful' },
                  { value: 'failed', label: 'Failed' },
                ]}
              />
              <Select
                id="payment-gateway-filter"
                label="Gateway"
                placeholder="All gateways"
                value={gatewayFilter}
                onChange={(e) => {
                  setGatewayFilter(e.target.value);
                  setError('');
                  setLoading(true);
                  void load(1, statusFilter, e.target.value, flaggedOnly);
                }}
                options={[
                  { value: 'paystack', label: 'Paystack' },
                  { value: 'flutterwave', label: 'Flutterwave' },
                ]}
              />
            </div>
            <label className="mb-4 flex items-center gap-2 text-sm text-neutral-700">
              <input
                type="checkbox"
                className="rounded border-neutral-300"
                checked={flaggedOnly}
                onChange={(e) => {
                  setFlaggedOnly(e.target.checked);
                  setError('');
                  setLoading(true);
                  void load(1, statusFilter, gatewayFilter, e.target.checked);
                }}
              />
              <span>
                Flagged for reconciliation only
                <span className="text-neutral-500">
                  {' '}
                  (overpayments and gateway mismatches needing review)
                </span>
              </span>
            </label>

            {!error && (payments === null || (loading && payments.length === 0)) && (
              <LoadingState label="Loading payments…" />
            )}
            {error && (
              <ErrorState
                message={error}
                onRetry={() => {
                  setError('');
                  setLoading(true);
                  void load(page, statusFilter, gatewayFilter, flaggedOnly);
                }}
              />
            )}
            {payments !== null && payments.length === 0 && !loading && (
              <EmptyState
                title="No payments found"
                description={
                  hasFilters
                    ? 'No payments match the current filters.'
                    : 'Payment records will appear here once parents start paying invoices.'
                }
              />
            )}
            {payments !== null && payments.length > 0 && (
              <>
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
                      </tr>
                    </thead>
                    <tbody>
                      {payments.map((payment) => (
                        <tr key={payment.id}>
                          <td className="font-medium text-neutral-900">
                            {formatMoney(payment.amount, payment.currency)}
                            {creditedLabel(payment) && (
                              <div className="text-sm font-normal text-neutral-500">
                                {creditedLabel(payment)}
                              </div>
                            )}
                          </td>
                          <td>{gatewayLabel(payment.gateway)}</td>
                          <td className="break-all">{paymentReference(payment)}</td>
                          <td>
                            {payment.invoice_id ? `#${payment.invoice_id}` : '—'}
                          </td>
                          <td>
                            {formatDate(payment.paid_at ?? payment.created_at)}
                          </td>
                          <td>
                            <PaymentStatusBadge status={payment.status} />
                            {paymentFlag(payment) && (
                              <div className="mt-1">
                                <Badge variant="warning">
                                  {paymentFlag(payment)}
                                </Badge>
                              </div>
                            )}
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
                        </tr>
                      ))}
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
                    void load(target, statusFilter, gatewayFilter, flaggedOnly);
                  }}
                />
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Payment reconciliations needing review</CardTitle>
          </CardHeader>
          <CardContent>
            <p className="mb-4 text-sm text-neutral-600">
              Signed gateway successes that matched no payment record (or a
              failed one). Money may have moved at the gateway without an
              invoice being credited — check each one against the gateway
              record, then credit the invoice, create a refund request, or
              dismiss it with a reason. Resolved records show their
              status/resolution and can no longer be actioned.
            </p>
            {reconciliationNotice && (
              <div className="mb-4">
                <Alert variant="success">{reconciliationNotice}</Alert>
              </div>
            )}
            {reconciliationWarning && (
              <div className="mb-4">
                <Alert variant="warning">{reconciliationWarning}</Alert>
              </div>
            )}
            {reconciliationsLoading && reconciliations === null && (
              <LoadingState label="Loading reconciliations…" />
            )}
            {reconciliationsError && (
              <ErrorState
                message={reconciliationsError}
                onRetry={() => void loadReconciliations()}
              />
            )}
            {!reconciliationsError &&
              reconciliations !== null &&
              reconciliations.length === 0 && (
                <EmptyState
                  title="No flagged reconciliations"
                  description="Nothing is waiting for manual reconciliation. Unmatched gateway successes will appear here if they occur."
                />
              )}
            {reconciliations !== null && reconciliations.length > 0 && (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Amount</th>
                        <th>Gateway</th>
                        <th>Reference</th>
                        <th>Reason</th>
                        <th>Payment</th>
                        <th>Date</th>
                        <th>Status</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {reconciliations.map((record) => {
                        const resolved = reconciliationResolved(record);
                        return (
                        <tr key={record.id}>
                          <td className="font-medium text-neutral-900">
                            {record.amount != null
                              ? formatMoney(
                                  record.amount,
                                  record.currency ?? undefined
                                )
                              : '—'}
                          </td>
                          <td>{gatewayLabel(record.gateway as Payment['gateway'])}</td>
                          <td className="break-all">
                            {record.gateway_reference ?? '—'}
                            {record.payer_email && (
                              <div className="text-sm text-neutral-500">
                                {record.payer_email}
                              </div>
                            )}
                          </td>
                          <td>{record.reason?.replace(/_/g, ' ') ?? '—'}</td>
                          <td>
                            {record.payment_id ? `#${record.payment_id}` : '—'}
                          </td>
                          <td>{formatDate(record.created_at)}</td>
                          <td>
                            <Badge
                              variant={
                                resolved
                                  ? record.status
                                      .toLowerCase()
                                      .includes('dismiss') ||
                                    record.resolution === 'dismiss'
                                    ? 'neutral'
                                    : 'success'
                                  : 'warning'
                              }
                            >
                              {reconciliationStatusLabel(record)}
                            </Badge>
                            {record.resolution_reason && (
                              <div className="mt-1 text-sm text-neutral-500">
                                {record.resolution_reason}
                              </div>
                            )}
                            {resolved && record.resolved_at && (
                              <div className="mt-1 text-sm text-neutral-500">
                                Resolved {formatDate(record.resolved_at)}
                              </div>
                            )}
                            {record.refund_id != null && (
                              <div className="mt-1 text-sm text-neutral-500">
                                Refund #{record.refund_id} — review it on
                                the Refunds page
                              </div>
                            )}
                            {!resolved && record.possible_duplicate && (
                              <div className="mt-1 text-sm text-amber-700">
                                Possible duplicate of already-accounted
                                money
                                {record.accounted_amount != null
                                  ? ` (${formatMoney(record.accounted_amount, record.currency ?? undefined)} accounted`
                                  : ''}
                                {record.delta_amount != null
                                  ? `, delta ${formatMoney(record.delta_amount, record.currency ?? undefined)})`
                                  : record.accounted_amount != null
                                    ? ')'
                                    : ''}
                                . Adjust moves only the delta; dismiss
                                merges it as the same money.
                              </div>
                            )}
                            {!resolved && isExcessReceivable(record) && (
                              <div className="mt-1 text-sm text-amber-700">
                                Excess refund receivable: the gateway
                                refunded more than the payment amount.
                                Recover it or write it off, then dismiss
                                with a reason.
                              </div>
                            )}
                            {!resolved &&
                              isRefundDiscrepancy(record) &&
                              record.gateway_status === 'pending' && (
                                <div className="mt-1 text-sm text-neutral-500">
                                  Pending at the gateway — adjust unlocks
                                  once it is processed.
                                </div>
                              )}
                          </td>
                          <td>
                            {resolved ? (
                              <span className="text-sm text-neutral-500">
                                Resolved
                              </span>
                            ) : (
                              <div className="flex flex-wrap gap-2">
                                {isExcessReceivable(record) ? null : isRefundDiscrepancy(record) ? (
                                  <>
                                    <Button
                                      size="sm"
                                      disabled={
                                        resolveBusy ||
                                        reconciliationsLoading ||
                                        record.gateway_status === 'pending'
                                      }
                                      onClick={() => openResolve(record, 'adjust')}
                                    >
                                      {record.possible_duplicate
                                        ? 'Adjust delta'
                                        : 'Adjust accounting'}
                                    </Button>
                                    {record.possible_duplicate && (
                                      <Button
                                        variant="outline"
                                        size="sm"
                                        disabled={
                                          resolveBusy ||
                                          reconciliationsLoading ||
                                          record.gateway_status === 'pending'
                                        }
                                        onClick={() =>
                                          openResolve(record, 'adjust_distinct')
                                        }
                                      >
                                        Confirm distinct
                                      </Button>
                                    )}
                                  </>
                                ) : (
                                  <>
                                    <Button
                                      size="sm"
                                      disabled={resolveBusy || reconciliationsLoading}
                                      onClick={() => openResolve(record, 'credit')}
                                    >
                                      Credit
                                    </Button>
                                    <Button
                                      variant="outline"
                                      size="sm"
                                      disabled={resolveBusy || reconciliationsLoading}
                                      onClick={() => openResolve(record, 'refund')}
                                    >
                                      Create refund
                                    </Button>
                                  </>
                                )}
                                <Button
                                  variant="ghost"
                                  size="sm"
                                  disabled={resolveBusy || reconciliationsLoading}
                                  onClick={() => openResolve(record, 'dismiss')}
                                >
                                  {record.possible_duplicate
                                    ? 'Merge (same money)'
                                    : 'Dismiss'}
                                </Button>
                              </div>
                            )}
                          </td>
                        </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </>
            )}
            {reconciliations !== null && (
              <div className="mt-4">
                <Button
                  variant="outline"
                  size="sm"
                  disabled={reconciliationsLoading || resolveBusy}
                  isLoading={reconciliationsLoading}
                  onClick={() => void loadReconciliations()}
                >
                  Refresh reconciliations
                </Button>
              </div>
            )}
          </CardContent>
        </Card>
      </div>

      <Modal
        isOpen={resolveTarget !== null}
        onClose={() => {
          if (!resolveBusy) setResolveTarget(null);
        }}
        title={
          resolveTarget?.action === 'credit'
            ? 'Credit this reconciliation?'
            : resolveTarget?.action === 'refund'
              ? 'Create a refund for this reconciliation?'
              : resolveTarget?.action === 'adjust'
                ? 'Adjust accounting to the gateway total?'
                : 'Dismiss this reconciliation?'
        }
      >
        {resolveTarget && (
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              Reconciliation #{resolveTarget.record.id}:{' '}
              {resolveTarget.record.amount != null
                ? formatMoney(
                    resolveTarget.record.amount,
                    resolveTarget.record.currency ?? undefined
                  )
                : 'amount not recorded'}{' '}
              via{' '}
              {gatewayLabel(
                resolveTarget.record.gateway as Payment['gateway']
              )}
              {resolveTarget.record.gateway_reference
                ? `, reference ${resolveTarget.record.gateway_reference}`
                : ''}
              {resolveTarget.record.payment_id
                ? `, payment #${resolveTarget.record.payment_id}`
                : ''}
              .
            </p>
            {resolveTarget.action === 'credit' && (
              <p className="text-sm text-neutral-600">
                This credits the amount to the linked invoice as money
                received, reducing the balance owed. Only do this when the
                gateway record confirms this exact amount and currency was
                paid for that invoice — crediting the wrong record
                understates what is still owed.
              </p>
            )}
            {resolveTarget.action === 'refund' && (
              <p className="text-sm text-neutral-600">
                This creates a refund request for the amount instead of
                crediting the invoice. No money moves yet: the refund must
                still be approved on the Refunds page and confirmed by the
                gateway before the payer is repaid.
              </p>
            )}
            {resolveTarget.action === 'adjust' && (
              <p className="text-sm text-neutral-600">
                {resolveTarget.record.possible_duplicate
                  ? 'This signal may re-report money already accounted on this payment (manual, no-id, or gateway-id entry). Adjusting moves accounting by the delta only (signal minus already-accounted), never the full amount again, and adopts the signal identity onto the accounted entry. Confirm distinct only when the gateway dashboard proves separate money.'
                  : 'This records the gateway refund total in accounting (invoice credit, refunded total and receipt follow it). Further refunds on this payment stay blocked until this is resolved. Only do this when the gateway record confirms this refund money actually left.'}
              </p>
            )}
            {resolveTarget.action === 'adjust_distinct' && (
              <p className="text-sm text-neutral-600">
                Only confirm distinct when the gateway dashboard proves
                this is a separate refund from the already-accounted
                entry. The full amount will be accounted on top of it.
              </p>
            )}
            {resolveTarget.action === 'dismiss' && (
              <p className="text-sm text-neutral-600">
                {resolveTarget.record.possible_duplicate
                  ? 'This confirms the signal is the same money as the already-accounted entry: accounting does not move, and the entry adopts the gateway identity so replays never re-flag. A reason is required.'
                  : isExcessReceivable(resolveTarget.record)
                    ? 'This closes the excess receivable once it has been recovered or written off. A reason is required.'
                    : 'This closes the record with no credit to any invoice and no refund. If money was actually taken for fees owed, credit it or create a refund instead. A reason is required.'}
              </p>
            )}
            {resolveError && <Alert variant="error">{resolveError}</Alert>}
            <Textarea
              id="reconciliation-resolve-reason"
              label={
                resolveTarget.action === 'dismiss'
                  ? 'Reason (required)'
                  : 'Reason (optional)'
              }
              placeholder={
                resolveTarget.action === 'dismiss'
                  ? 'Why is no credit or refund due?'
                  : 'Note for the record (optional)'
              }
              value={resolveReason}
              onChange={(e) => setResolveReason(e.target.value)}
            />
            <div className="flex flex-wrap gap-2">
              <Button
                variant={
                  resolveTarget.action === 'dismiss' ? 'danger' : 'primary'
                }
                disabled={
                  resolveTarget.action === 'dismiss' &&
                  resolveReason.trim().length < 3
                }
                isLoading={resolveBusy}
                onClick={() => void submitResolve()}
              >
                {resolveTarget.action === 'credit'
                  ? 'Credit invoice'
                  : resolveTarget.action === 'refund'
                    ? 'Create refund request'
                    : resolveTarget.action === 'adjust'
                      ? 'Adjust accounting'
                      : 'Dismiss reconciliation'}
              </Button>
              <Button
                variant="outline"
                disabled={resolveBusy}
                onClick={() => setResolveTarget(null)}
              >
                Cancel
              </Button>
            </div>
          </div>
        )}
      </Modal>
    </AdminLayout>
  );
}
