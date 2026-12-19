'use client';

import { Alert, Badge, Button, Spinner } from '@/components/ui';
import type { Invoice, Payment } from '@/types';

/** Shared bits for the parent/admin payment screens. */

export function studentName(invoice: Invoice): string {
  if (invoice.student) {
    if (invoice.student.name) return invoice.student.name;
    const fullName =
      `${invoice.student.first_name} ${invoice.student.last_name}`.trim();
    if (fullName) return fullName;
  }
  return `Student #${invoice.student_id}`;
}

export function studentClassLabel(invoice: Invoice): string | null {
  const studentClass = invoice.student?.class;
  if (!studentClass) return null;
  return typeof studentClass === 'string' ? studentClass : studentClass.name;
}

export function paymentReference(payment: Payment): string {
  return payment.gateway_reference ?? payment.reference ?? '—';
}

export function InvoiceStatusBadge({ status }: { status: Invoice['status'] }) {
  const variant =
    status === 'paid' ? 'success' : status === 'partial' ? 'warning' : 'error';
  const label =
    status === 'paid' ? 'Paid' : status === 'partial' ? 'Part-paid' : 'Pending';
  return <Badge variant={variant}>{label}</Badge>;
}

export function PaymentStatusBadge({ status }: { status: Payment['status'] }) {
  const variant =
    status === 'successful' ? 'success' : status === 'pending' ? 'warning' : 'error';
  const label =
    status === 'successful'
      ? 'Successful'
      : status === 'pending'
        ? 'Pending'
        : 'Failed';
  return <Badge variant={variant}>{label}</Badge>;
}

export function gatewayLabel(gateway: Payment['gateway']): string {
  return gateway === 'paystack' ? 'Paystack' : 'Flutterwave';
}

export function LoadingState({ label = 'Loading…' }: { label?: string }) {
  return (
    <div className="flex items-center justify-center gap-3 py-10 text-neutral-600">
      <Spinner />
      <span className="text-sm">{label}</span>
    </div>
  );
}

export function ErrorState({
  message,
  onRetry,
}: {
  message: string;
  onRetry?: () => void;
}) {
  return (
    <div className="space-y-3">
      <Alert variant="error">{message}</Alert>
      {onRetry && (
        <Button variant="outline" size="sm" onClick={onRetry}>
          Try again
        </Button>
      )}
    </div>
  );
}

export function Pagination({
  currentPage,
  lastPage,
  total,
  onPageChange,
  disabled = false,
}: {
  currentPage: number | null;
  lastPage: number | null;
  total: number | null;
  onPageChange: (page: number) => void;
  disabled?: boolean;
}) {
  if (!currentPage || !lastPage || lastPage <= 1) return null;
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
      <p className="text-sm text-neutral-600">
        Page {currentPage} of {lastPage}
        {total !== null ? ` · ${total} record${total === 1 ? '' : 's'}` : ''}
      </p>
      <div className="flex gap-2">
        <Button
          variant="outline"
          size="sm"
          disabled={disabled || currentPage <= 1}
          onClick={() => onPageChange(currentPage - 1)}
        >
          Previous
        </Button>
        <Button
          variant="outline"
          size="sm"
          disabled={disabled || currentPage >= lastPage}
          onClick={() => onPageChange(currentPage + 1)}
        >
          Next
        </Button>
      </div>
    </div>
  );
}
