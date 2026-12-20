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
  useToast,
  type BadgeProps,
} from '@/components/ui';
import {
  ENQUIRY_STATUSES,
  enquiriesService,
  type AdminEnquiry,
  type EnquiryStatus,
} from '@/lib/api/admin-records';
import { parseApiError } from '@/lib/api/errors';
import { formatDate } from '@/lib/utils/money';

const STATUS_LABELS: Record<string, string> = {
  new: 'New',
  read: 'Read',
  replied: 'Replied',
  archived: 'Archived',
};

const STATUS_VARIANTS: Record<string, BadgeProps['variant']> = {
  new: 'primary',
  read: 'neutral',
  replied: 'success',
  archived: 'warning',
};

export default function AdminEnquiriesPage() {
  const { toast } = useToast();
  const [enquiries, setEnquiries] = useState<AdminEnquiry[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [selected, setSelected] = useState<AdminEnquiry | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [updatingId, setUpdatingId] = useState<string | null>(null);
  const requestRef = useRef(0);

  const load = useCallback(async () => {
    const request = ++requestRef.current;
    setLoading(true);
    setError(null);
    try {
      const rows = await enquiriesService.list({
        search,
        status: statusFilter || undefined,
      });
      if (requestRef.current === request) setEnquiries(rows);
    } catch (err) {
      if (requestRef.current === request) {
        setError(parseApiError(err, 'Could not load enquiries.').message);
      }
    } finally {
      if (requestRef.current === request) setLoading(false);
    }
  }, [search, statusFilter]);

  // Debounce search/filter changes into one request.
  useEffect(() => {
    const timer = window.setTimeout(() => void load(), 300);
    return () => window.clearTimeout(timer);
  }, [load]);

  // Client-side pass as a safety net if the API ignores the filters.
  const visible = useMemo(() => {
    const term = search.trim().toLowerCase();
    return enquiries.filter((enquiry) => {
      if (statusFilter && enquiry.status !== statusFilter) return false;
      if (!term) return true;
      return [enquiry.name, enquiry.email, enquiry.subject, enquiry.message]
        .filter(Boolean)
        .some((value) => value!.toLowerCase().includes(term));
    });
  }, [enquiries, search, statusFilter]);

  const newCount = useMemo(
    () => enquiries.filter((enquiry) => enquiry.status === 'new').length,
    [enquiries]
  );

  const updateStatus = useCallback(
    async (enquiry: AdminEnquiry, status: EnquiryStatus) => {
      if (enquiry.status === status) return;
      setUpdatingId(String(enquiry.id));
      try {
        const updated = await enquiriesService.updateStatus(enquiry.id, status);
        // Trust the server row when it carries the new status; else
        // apply the confirmed status locally.
        const merged: AdminEnquiry = {
          ...enquiry,
          ...updated,
          id: enquiry.id,
          status: updated.status || status,
          message: updated.message || enquiry.message,
          name: updated.name !== '—' ? updated.name : enquiry.name,
        };
        setEnquiries((rows) =>
          rows.map((row) => (String(row.id) === String(enquiry.id) ? merged : row))
        );
        setSelected((current) =>
          current && String(current.id) === String(enquiry.id) ? merged : current
        );
        toast({
          title: 'Enquiry updated',
          description: `Marked as ${STATUS_LABELS[status] ?? status}.`,
          variant: 'success',
        });
      } catch (err) {
        toast({
          title: 'Could not update enquiry',
          description: parseApiError(err, 'Please try again.').message,
          variant: 'error',
        });
      } finally {
        setUpdatingId(null);
      }
    },
    [toast]
  );

  const openDetail = useCallback(async (enquiry: AdminEnquiry) => {
    setSelected(enquiry);
    setDetailLoading(true);
    try {
      const detail = await enquiriesService.get(enquiry.id);
      // Only replace fields the detail actually carries.
      setSelected((current) =>
        current && String(current.id) === String(enquiry.id)
          ? {
              ...current,
              ...detail,
              id: current.id,
              message: detail.message || current.message,
              name: detail.name !== '—' ? detail.name : current.name,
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
          title="Enquiries"
          subtitle="Messages sent through the public contact form."
        />

        <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
          <div className="flex-1">
            <Input
              label="Search enquiries"
              name="enquiry-search"
              type="search"
              placeholder="Name, email, subject or message…"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
            />
          </div>
          <div className="sm:w-52">
            <Select
              label="Status"
              name="enquiry-status"
              value={statusFilter}
              onChange={(event) => setStatusFilter(event.target.value)}
              options={[
                { value: '', label: 'All statuses' },
                ...ENQUIRY_STATUSES.map((status) => ({
                  value: status,
                  label: STATUS_LABELS[status],
                })),
              ]}
            />
          </div>
        </div>

        {!loading && !error && newCount > 0 && !statusFilter && (
          <p className="text-sm text-neutral-600" role="status">
            {newCount} new {newCount === 1 ? 'enquiry' : 'enquiries'} awaiting
            attention.
          </p>
        )}

        {loading ? (
          <div className="flex items-center gap-3 text-neutral-600" role="status">
            <Spinner /> Loading enquiries…
          </div>
        ) : error ? (
          <Alert variant="error" title="Enquiries unavailable">
            <p>{error}</p>
            <Button variant="outline" size="sm" className="mt-3" onClick={() => void load()}>
              Try again
            </Button>
          </Alert>
        ) : visible.length === 0 ? (
          <EmptyState
            title={search || statusFilter ? 'No matching enquiries' : 'No enquiries yet'}
            description={
              search || statusFilter
                ? 'Try a different search term or status filter.'
                : 'Messages from the public contact form will appear here.'
            }
          />
        ) : (
          <TableWrapper label="Enquiries">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>From</TableHead>
                  <TableHead>Subject</TableHead>
                  <TableHead>Received</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead>
                    <span className="sr-only">Actions</span>
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {visible.map((enquiry) => (
                  <TableRow key={String(enquiry.id)}>
                    <TableCell>
                      <div className="font-medium text-neutral-900">{enquiry.name}</div>
                      {enquiry.email && (
                        <div className="text-xs text-neutral-500">{enquiry.email}</div>
                      )}
                    </TableCell>
                    <TableCell>
                      <div className="max-w-xs truncate">
                        {enquiry.subject || enquiry.message || '—'}
                      </div>
                    </TableCell>
                    <TableCell className="whitespace-nowrap">
                      {formatDate(enquiry.created_at)}
                    </TableCell>
                    <TableCell>
                      <Badge variant={STATUS_VARIANTS[enquiry.status] ?? 'neutral'}>
                        {STATUS_LABELS[enquiry.status] ?? enquiry.status}
                      </Badge>
                    </TableCell>
                    <TableCell className="whitespace-nowrap text-right">
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => void openDetail(enquiry)}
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
        title="Enquiry details"
        size="lg"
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
                <dt className="font-semibold text-neutral-700">From</dt>
                <dd className="text-neutral-600">{selected.name}</dd>
              </div>
              <div>
                <dt className="font-semibold text-neutral-700">Received</dt>
                <dd className="text-neutral-600">{formatDate(selected.created_at)}</dd>
              </div>
              {selected.email && (
                <div>
                  <dt className="font-semibold text-neutral-700">Email</dt>
                  <dd>
                    <a
                      href={`mailto:${selected.email}`}
                      className="text-primary-600 hover:underline"
                    >
                      {selected.email}
                    </a>
                  </dd>
                </div>
              )}
              {selected.phone && (
                <div>
                  <dt className="font-semibold text-neutral-700">Phone</dt>
                  <dd className="text-neutral-600">{selected.phone}</dd>
                </div>
              )}
              {selected.subject && (
                <div className="sm:col-span-2">
                  <dt className="font-semibold text-neutral-700">Subject</dt>
                  <dd className="text-neutral-600">{selected.subject}</dd>
                </div>
              )}
              <div className="sm:col-span-2">
                <dt className="font-semibold text-neutral-700">Message</dt>
                <dd className="whitespace-pre-wrap text-neutral-600">
                  {selected.message || '—'}
                </dd>
              </div>
            </dl>
            <div className="flex flex-col gap-3 border-t border-neutral-100 pt-4 sm:flex-row sm:items-end sm:justify-between">
              <div className="sm:w-56">
                <Select
                  label="Status"
                  name="enquiry-detail-status"
                  value={selected.status}
                  disabled={updatingId === String(selected.id)}
                  onChange={(event) =>
                    void updateStatus(selected, event.target.value as EnquiryStatus)
                  }
                  options={ENQUIRY_STATUSES.map((status) => ({
                    value: status,
                    label: STATUS_LABELS[status],
                  }))}
                />
              </div>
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
