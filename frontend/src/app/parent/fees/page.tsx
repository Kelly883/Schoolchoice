'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
  Select,
} from '@/components/ui';
import { useAuth } from '@/lib/auth/AuthContext';
import { parseApiError } from '@/lib/api/errors';
import {
  paymentsService,
  type PaymentGateway,
} from '@/lib/api/payments';
import { formatDate, formatMoney, parseAmount } from '@/lib/utils/money';
import {
  ErrorState,
  InvoiceStatusBadge,
  LoadingState,
  studentClassLabel,
  studentName,
} from '@/features/payments/ui';
import type { Invoice } from '@/types';

interface PayState {
  gateway: PaymentGateway;
  /** Amount the parent typed; empty means "pay the full balance". */
  amount: string;
  isSubmitting: boolean;
  error: string;
}

const defaultPayState: PayState = {
  gateway: 'paystack',
  amount: '',
  isSubmitting: false,
  error: '',
};

export default function ParentFeesPage() {
  const { user } = useAuth();
  const [invoices, setInvoices] = useState<Invoice[] | null>(null);
  const [loadError, setLoadError] = useState('');
  const [payStates, setPayStates] = useState<Record<number, PayState>>({});

  const load = useCallback(async () => {
    try {
      const { items } = await paymentsService.getParentInvoices();
      setInvoices(items);
    } catch (err) {
      setInvoices(null);
      setLoadError(
        parseApiError(err, 'Could not load your invoices. Please try again.').message
      );
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  const groups = useMemo(() => {
    if (!invoices) return [];
    const byStudent = new Map<
      number,
      { name: string; admission: string | null; classLabel: string | null; invoices: Invoice[] }
    >();
    for (const invoice of invoices) {
      const existing = byStudent.get(invoice.student_id);
      if (existing) {
        existing.invoices.push(invoice);
      } else {
        byStudent.set(invoice.student_id, {
          name: studentName(invoice),
          admission: invoice.student?.admission_number ?? null,
          classLabel: studentClassLabel(invoice),
          invoices: [invoice],
        });
      }
    }
    return [...byStudent.values()];
  }, [invoices]);

  const totalOutstanding = useMemo(() => {
    if (!invoices) return null;
    return invoices.reduce((sum, invoice) => sum + (parseAmount(invoice.balance) ?? 0), 0);
  }, [invoices]);

  const updatePayState = (invoiceId: number, patch: Partial<PayState>) => {
    setPayStates((prev) => ({
      ...prev,
      [invoiceId]: { ...(prev[invoiceId] ?? defaultPayState), ...patch },
    }));
  };

  const handlePay = async (invoice: Invoice) => {
    const state = payStates[invoice.id] ?? defaultPayState;
    const balance = parseAmount(invoice.balance);

    if (balance === null || balance <= 0) {
      updatePayState(invoice.id, {
        error: 'This invoice has no outstanding balance to pay.',
      });
      return;
    }

    let amount: number | undefined;
    if (state.amount.trim() !== '') {
      const parsed = Number(state.amount);
      if (!Number.isFinite(parsed) || parsed <= 0) {
        updatePayState(invoice.id, {
          error: 'Enter an amount greater than zero, or leave it blank to pay the full balance.',
        });
        return;
      }
      if (parsed > balance) {
        updatePayState(invoice.id, {
          error: `Amount cannot exceed the outstanding balance of ${formatMoney(balance)}.`,
        });
        return;
      }
      amount = Math.round(parsed * 100) / 100;
    }

    updatePayState(invoice.id, { isSubmitting: true, error: '' });
    try {
      const result = await paymentsService.initialize(state.gateway, {
        invoice_id: invoice.id,
        ...(amount !== undefined ? { amount } : {}),
        ...(user?.email ? { email: user.email } : {}),
      });
      // Hand off to the gateway's hosted checkout. The gateway redirects
      // back to /payments/callback, which verifies before showing success.
      window.location.href = result.authorization_url;
    } catch (err) {
      updatePayState(invoice.id, {
        isSubmitting: false,
        error: parseApiError(
          err,
          'Could not start the payment. No money has been taken — please try again.'
        ).message,
      });
    }
  };

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Fees & Balances"
          subtitle="View and pay school fees for your children."
        />

        {invoices === null && !loadError && (
          <Card>
            <CardContent>
              <LoadingState label="Loading your invoices…" />
            </CardContent>
          </Card>
        )}

        {loadError && (
          <Card>
            <CardContent>
              <ErrorState
                message={loadError}
                onRetry={() => {
                  setLoadError('');
                  void load();
                }}
              />
            </CardContent>
          </Card>
        )}

        {invoices !== null && invoices.length === 0 && (
          <Card>
            <CardContent>
              <EmptyState
                title="No invoices yet"
                description="There are no fee invoices for your children at the moment. When the school issues an invoice, it will appear here."
              />
            </CardContent>
          </Card>
        )}

        {invoices !== null && invoices.length > 0 && (
          <>
            <Card>
              <CardContent>
                <p className="text-sm text-neutral-600">Total outstanding balance</p>
                <p className="text-3xl font-bold text-neutral-900">
                  {formatMoney(totalOutstanding)}
                </p>
                <p className="mt-1 text-sm text-neutral-600">
                  See your{' '}
                  <Link href="/parent/payments" className="text-primary-700 underline">
                    payment history and receipts
                  </Link>
                  .
                </p>
              </CardContent>
            </Card>

            {groups.map((group) => (
              <Card key={group.name + (group.admission ?? '')}>
                <CardHeader>
                  <CardTitle>
                    {group.name}
                    {(group.admission || group.classLabel) && (
                      <span className="ml-2 text-sm font-normal text-neutral-500">
                        {[group.admission, group.classLabel]
                          .filter(Boolean)
                          .join(' · ')}
                      </span>
                    )}
                  </CardTitle>
                </CardHeader>
                <CardContent>
                  <ul className="divide-y divide-neutral-100">
                    {group.invoices.map((invoice) => {
                      const balance = parseAmount(invoice.balance);
                      const payable =
                        invoice.status !== 'paid' && balance !== null && balance > 0;
                      const state = payStates[invoice.id] ?? defaultPayState;
                      return (
                        <li key={invoice.id} className="py-4 first:pt-0 last:pb-0">
                          <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                              <p className="font-medium text-neutral-900">
                                Invoice #{invoice.id}
                              </p>
                              <p className="text-sm text-neutral-600">
                                Due {formatDate(invoice.due_date)}
                                {invoice.paid_at &&
                                  ` · Paid ${formatDate(invoice.paid_at)}`}
                              </p>
                            </div>
                            <InvoiceStatusBadge status={invoice.status} />
                          </div>

                          <dl className="mt-3 grid grid-cols-3 gap-3 text-sm">
                            <div>
                              <dt className="text-neutral-500">Amount</dt>
                              <dd className="font-medium text-neutral-900">
                                {formatMoney(invoice.amount)}
                              </dd>
                            </div>
                            <div>
                              <dt className="text-neutral-500">Paid</dt>
                              <dd className="font-medium text-neutral-900">
                                {formatMoney(invoice.paid_amount)}
                              </dd>
                            </div>
                            <div>
                              <dt className="text-neutral-500">Balance</dt>
                              <dd className="font-medium text-neutral-900">
                                {formatMoney(invoice.balance)}
                              </dd>
                            </div>
                          </dl>

                          {payable && (
                            <div className="mt-4 space-y-3 rounded-lg bg-neutral-50 p-4">
                              {state.error && (
                                <Alert variant="error">{state.error}</Alert>
                              )}
                              <div className="grid gap-3 sm:grid-cols-3">
                                <Select
                                  id={`gateway-${invoice.id}`}
                                  label="Pay with"
                                  value={state.gateway}
                                  disabled={state.isSubmitting}
                                  onChange={(e) =>
                                    updatePayState(invoice.id, {
                                      gateway: e.target.value as PaymentGateway,
                                      error: '',
                                    })
                                  }
                                  options={[
                                    { value: 'paystack', label: 'Paystack' },
                                    { value: 'flutterwave', label: 'Flutterwave' },
                                  ]}
                                />
                                <Input
                                  id={`amount-${invoice.id}`}
                                  label="Amount (₦, optional)"
                                  type="number"
                                  inputMode="decimal"
                                  min="0"
                                  step="0.01"
                                  placeholder={balance?.toFixed(2)}
                                  helperText="Leave blank to pay the full balance."
                                  value={state.amount}
                                  disabled={state.isSubmitting}
                                  onChange={(e) =>
                                    updatePayState(invoice.id, {
                                      amount: e.target.value,
                                      error: '',
                                    })
                                  }
                                />
                                <div className="flex items-end">
                                  <Button
                                    className="w-full"
                                    isLoading={state.isSubmitting}
                                    onClick={() => void handlePay(invoice)}
                                  >
                                    {state.isSubmitting
                                      ? 'Redirecting…'
                                      : `Pay ${formatMoney(
                                          state.amount.trim() !== '' &&
                                            Number.isFinite(Number(state.amount)) &&
                                            Number(state.amount) > 0
                                            ? Number(state.amount)
                                            : balance
                                        )}`}
                                  </Button>
                                </div>
                              </div>
                              <p className="text-xs text-neutral-500">
                                You will be redirected to{' '}
                                {state.gateway === 'paystack'
                                  ? 'Paystack'
                                  : 'Flutterwave'}{' '}
                                to complete payment securely.
                              </p>
                            </div>
                          )}
                        </li>
                      );
                    })}
                  </ul>
                </CardContent>
              </Card>
            ))}
          </>
        )}
      </div>
    </ParentLayout>
  );
}
