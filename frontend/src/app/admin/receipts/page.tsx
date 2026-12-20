'use client';

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  EmptyState,
  Input,
  Modal,
  Select,
  Spinner,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
  TableWrapper,
  type BadgeProps,
} from '@/components/ui';
import {
  receiptsService,
  type AdminReceipt,
} from '@/lib/api/admin-records';
import { parseApiError } from '@/lib/api/errors';
import { formatDate, formatMoney } from '@/lib/utils/money';

function statusVariant(status: string | null): BadgeProps['variant'] {
  switch ((status ?? '').toLowerCase()) {
    case 'paid':
    case 'issued':
    case 'completed':
    case 'success':
      return 'success';
    case 'pending':
    case 'processing':
      return 'warning';
    case 'void':
    case 'voided':
    case 'cancelled':
    case 'failed':
      return 'error';
    case 'refunded':
    case 'partially_refunded':
      return 'secondary';
    default:
      return 'neutral';
  }
}

function statusLabel(status: string | null): string {
  if (!status) return '—';
  return status
    .replace(/[_-]+/g, ' ')
    .replace(/\b\w/g, (letter) => letter.toUpperCase());
}

export default function AdminReceiptsPage() {
  const [receipts, setReceipts] = useState<AdminReceipt[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [selected, setSelected] = useState<AdminReceipt | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const requestRef = useRef(0);

  const load = useCallback(async () => {
    const request = ++requestRef.current;
    setLoading(true);
    setError(null);
    try {
      const rows = await receiptsService.list({
        search,
        status: statusFilter || undefined,
      });
      if (requestRef.current === request) setReceipts(rows);
    } catch (err) {
      if (requestRef.current === request) {
        setError(parseApiError(err, 'Could not load receipts.').message);
      }
    } finally {
      if (requestRef.current === request) setLoading(false);
    }
  }, [search, statusFilter]);

  useEffect(() => {
    const timer = window.setTimeout(() => void load(), 300);
    return () => window.clearTimeout(timer);
  }, [load]);

  // Status options come from the data itself — no invented statuses.
  const statusOptions = useMemo(() => {
    const seen = new Set<string>();
    for (const receipt of receipts) {
      if (receipt.status) seen.add(receipt.status);
    }
    if (statusFilter) seen.add(statusFilter);
    return [...seen].sort();
  }, [receipts, statusFilter]);

  // Client-side pass as a safety net if the API ignores the filters.
  const visible = useMemo(() => {
    const term = search.trim().toLowerCase();
    return receipts.filter((receipt) => {
      if (statusFilter && receipt.status !== statusFilter) return false;
      if (!term) return true;
      return [
        receipt.receipt_number,
        receipt.payer_name,
        receipt.student_name,
        receipt.invoice_number,
        receipt.description,
      ]
        .filter(Boolean)
        .some((value) => value!.toLowerCase().includes(term));
    });
  }, [receipts, search, statusFilter]);

  const openDetail = useCallback(async (receipt: AdminReceipt) => {
    setSelected(receipt);
    setDetailLoading(true);
    try {
      const detail = await receiptsService.get(receipt.id);
      setSelected((current) =>
        current && String(current.id) === String(receipt.id)
          ? {
              ...current,
              ...Object.fromEntries(
                Object.entries(detail).filter(([, value]) => value !== null && value !== '')
              ),
              id: current.id,
            }
          : current
      );
    } catch {
      // The list row already has the essentials; detail is best-effort.
    } finally {
      setDetailLoading(false);
    }
  }, []);

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Receipts"
          subtitle="Payment receipts issued by the school. Read-only."
        />

        <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
          <div className="flex-1">
            <Input
              label="Search receipts"
              name="receipt-search"
              type="search"
              placeholder="Receipt number, payer, student or invoice…"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
            />
          </div>
          <div className="sm:w-52">
            <Select
              label="Status"
              name="receipt-status"
              value={statusFilter}
              onChange={(event) => setStatusFilter(event.target.value)}
              options={[
                { value: '', label: 'All statuses' },
                ...statusOptions.map((status) => ({
                  value: status,
                  label: statusLabel(status),
                })),
              ]}
            />
          </div>
        </div>

        {loading ? (
          <div className="flex items-center gap-3 text-neutral-600" role="status">
            <Spinner /> Loading receipts…
          </div>
        ) : error ? (
          <Alert variant="error" title="Receipts unavailable">
            <p>{error}</p>
            <Button variant="outline" size="sm" className="mt-3" onClick={() => void load()}>
              Try again
            </Button>
          </Alert>
        ) : visible.length === 0 ? (
          <EmptyState
            title={search || statusFilter ? 'No matching receipts' : 'No receipts yet'}
            description={
              search || statusFilter
                ? 'Try a different search term or status filter.'
                : 'Receipts issued for fee payments will appear here.'
            }
          />
        ) : (
          <TableWrapper label="Receipts">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Receipt</TableHead>
                  <TableHead>Payer / Student</TableHead>
                  <TableHead>Amount</TableHead>
                  <TableHead>Issued</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead>
                    <span className="sr-only">Actions</span>
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {visible.map((receipt) => (
                  <TableRow key={String(receipt.id)}>
                    <TableCell>
                      <div className="font-medium text-neutral-900">
                        {receipt.receipt_number ?? `#${receipt.id}`}
                      </div>
                      {receipt.invoice_number && (
                        <div className="text-xs text-neutral-500">
                          Invoice {receipt.invoice_number}
                        </div>
                      )}
                    </TableCell>
                    <TableCell>
                      <div>{receipt.payer_name ?? '—'}</div>
                      {receipt.student_name && (
                        <div className="text-xs text-neutral-500">
                          {receipt.student_name}
                        </div>
                      )}
                    </TableCell>
                    <TableCell className="whitespace-nowrap font-medium text-neutral-900">
                      {formatMoney(receipt.amount, receipt.currency ?? 'NGN')}
                    </TableCell>
                    <TableCell className="whitespace-nowrap">
                      {formatDate(receipt.issued_at ?? receipt.created_at)}
                    </TableCell>
                    <TableCell>
                      <Badge variant={statusVariant(receipt.status)}>
                        {statusLabel(receipt.status)}
                      </Badge>
                    </TableCell>
                    <TableCell className="whitespace-nowrap text-right">
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => void openDetail(receipt)}
                      >
                        View
                      </Button>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </TableWrapper>
        )}
      </div>

      <Modal
        isOpen={selected !== null}
        onClose={() => setSelected(null)}
        title="Receipt details"
        size="md"
      >
        {selected && (
          <div className="space-y-4">
            {detailLoading && (
              <p className="flex items-center gap-2 text-sm text-neutral-500" role="status">
                <Spinner size="sm" /> Loading full details…
              </p>
            )}
            <dl className="grid gap-3 text-sm sm:grid-cols-2">
              <div>
                <dt className="font-semibold text-neutral-700">Receipt number</dt>
                <dd className="text-neutral-600">
                  {selected.receipt_number ?? `#${selected.id}`}
                </dd>
              </div>
              <div>
                <dt className="font-semibold text-neutral-700">Status</dt>
                <dd>
                  <Badge variant={statusVariant(selected.status)}>
                    {statusLabel(selected.status)}
                  </Badge>
                </dd>
              </div>
              <div>
                <dt className="font-semibold text-neutral-700">Amount</dt>
                <dd className="font-medium text-neutral-900">
                  {formatMoney(selected.amount, selected.currency ?? 'NGN')}
                </dd>
              </div>
              <div>
                <dt className="font-semibold text-neutral-700">Issued</dt>
                <dd className="text-neutral-600">
                  {formatDate(selected.issued_at ?? selected.created_at)}
                </dd>
              </div>
              {selected.payer_name && (
                <div>
                  <dt className="font-semibold text-neutral-700">Payer</dt>
                  <dd className="text-neutral-600">{selected.payer_name}</dd>
                </div>
              )}
              {selected.student_name && (
                <div>
                  <dt className="font-semibold text-neutral-700">Student</dt>
                  <dd className="text-neutral-600">{selected.student_name}</dd>
                </div>
              )}
              {selected.invoice_number && (
                <div>
                  <dt className="font-semibold text-neutral-700">Invoice</dt>
                  <dd className="text-neutral-600">{selected.invoice_number}</dd>
                </div>
              )}
              {selected.payment_method && (
                <div>
                  <dt className="font-semibold text-neutral-700">Payment method</dt>
                  <dd className="text-neutral-600">
                    {statusLabel(selected.payment_method)}
                  </dd>
                </div>
              )}
              {selected.description && (
                <div className="sm:col-span-2">
                  <dt className="font-semibold text-neutral-700">Description</dt>
                  <dd className="whitespace-pre-wrap text-neutral-600">
                    {selected.description}
                  </dd>
                </div>
              )}
            </dl>
            <div className="flex justify-end border-t border-neutral-100 pt-4">
              <Button variant="outline" onClick={() => setSelected(null)}>
                Close
              </Button>
            </div>
          </div>
        )}
      </Modal>
    </AdminLayout>
  );
}
