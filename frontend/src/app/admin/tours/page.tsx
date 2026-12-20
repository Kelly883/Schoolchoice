'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  EmptyState,
  Input,
  Modal,
  Pager,
  SearchBar,
  Select,
  Spinner,
  useToast,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  toursService,
  type AdminTour,
  type TourStatus,
} from '@/lib/api/wave2';
import { formatDate } from '@/lib/utils/money';

const STATUS_OPTIONS = [
  { value: '', label: 'All statuses' },
  { value: 'pending', label: 'Pending' },
  { value: 'confirmed', label: 'Confirmed' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
];

function statusVariant(status: TourStatus) {
  switch (status) {
    case 'confirmed':
      return 'success' as const;
    case 'pending':
      return 'warning' as const;
    case 'cancelled':
      return 'error' as const;
    default:
      return 'neutral' as const;
  }
}

function tourWhen(tour: AdminTour): string {
  const date = tour.preferred_date ? formatDate(tour.preferred_date) : '—';
  return tour.preferred_time ? `${date} · ${tour.preferred_time}` : date;
}

export default function AdminToursPage() {
  const { toast } = useToast();
  const [items, setItems] = useState<AdminTour[] | null>(null);
  const [loadError, setLoadError] = useState('');
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  const [detail, setDetail] = useState<AdminTour | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [actionError, setActionError] = useState('');
  const [confirmCancel, setConfirmCancel] = useState<AdminTour | null>(null);
  const [reschedule, setReschedule] = useState<AdminTour | null>(null);
  const [rescheduleForm, setRescheduleForm] = useState({ date: '', time: '' });
  const [rescheduleError, setRescheduleError] = useState('');
  const [rescheduleFieldErrors, setRescheduleFieldErrors] = useState<
    Record<string, string>
  >({});

  const load = useCallback(async () => {
    setLoadError('');
    try {
      const result = await toursService.list({
        search: search || undefined,
        status: statusFilter || undefined,
        page,
        per_page: 20,
      });
      setItems(result.items);
      setLastPage(result.lastPage);
      setTotal(result.total);
    } catch (err) {
      setItems([]);
      setLoadError(parseApiError(err, 'Could not load school tours.').message);
    }
  }, [search, statusFilter, page]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  function applyUpdated(updated: AdminTour) {
    setItems((current) =>
      current
        ? current.map((tour) => (tour.id === updated.id ? updated : tour))
        : current
    );
    setDetail((current) =>
      current && current.id === updated.id ? updated : current
    );
  }

  async function openDetail(tour: AdminTour) {
    setDetail(tour);
    setDetailLoading(true);
    setActionError('');
    try {
      setDetail(await toursService.get(tour.id));
    } catch {
      // Keep the list row as the detail; it carries the same fields.
    } finally {
      setDetailLoading(false);
    }
  }

  async function changeStatus(tour: AdminTour, status: TourStatus) {
    setBusyId(tour.id);
    setActionError('');
    try {
      const updated = await toursService.update(tour.id, { status });
      applyUpdated(updated);
      toast({
        title:
          status === 'confirmed'
            ? 'Tour confirmed'
            : status === 'cancelled'
              ? 'Tour cancelled'
              : `Tour marked ${status}`,
        description: `${tour.parent_name} · ${tourWhen(updated)}`,
        variant: 'success',
      });
      setConfirmCancel(null);
      // A status filter may now exclude this row; refresh the list.
      if (statusFilter && statusFilter !== status) void load();
    } catch (err) {
      setActionError(
        parseApiError(err, 'Could not update this tour.').message
      );
    } finally {
      setBusyId(null);
    }
  }

  function startReschedule(tour: AdminTour) {
    setReschedule(tour);
    setRescheduleForm({
      date: tour.preferred_date?.slice(0, 10) ?? '',
      time: tour.preferred_time?.slice(0, 5) ?? '',
    });
    setRescheduleError('');
    setRescheduleFieldErrors({});
  }

  async function submitReschedule(event: FormEvent) {
    event.preventDefault();
    if (!reschedule) return;
    if (!rescheduleForm.date) {
      setRescheduleFieldErrors({ preferred_date: 'Choose a new date.' });
      return;
    }
    setBusyId(reschedule.id);
    setRescheduleError('');
    setRescheduleFieldErrors({});
    try {
      const updated = await toursService.update(reschedule.id, {
        preferred_date: rescheduleForm.date,
        preferred_time: rescheduleForm.time || null,
        // Rescheduling a pending request confirms the new slot;
        // a cancelled/completed tour keeps its status.
        ...(reschedule.status === 'pending'
          ? { status: 'confirmed' as TourStatus }
          : {}),
      });
      applyUpdated(updated);
      toast({
        title: 'Tour rescheduled',
        description: `${updated.parent_name} · ${tourWhen(updated)}`,
        variant: 'success',
      });
      setReschedule(null);
    } catch (err) {
      const parsed = parseApiError(err, 'Could not reschedule this tour.');
      setRescheduleError(parsed.message);
      setRescheduleFieldErrors(parsed.fieldErrors);
    } finally {
      setBusyId(null);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="School Tours"
          subtitle="Tour requests from prospective parents. Confirm, reschedule or cancel each booking."
        />

        <div className="flex flex-wrap items-end gap-3">
          <SearchBar
            value={search}
            onSearch={(term) => {
              setSearch(term);
              setPage(1);
            }}
            placeholder="Name, email or phone"
            className="flex-1"
          />
          <div className="w-48">
            <Select
              label="Status"
              value={statusFilter}
              onChange={(event) => {
                setStatusFilter(event.target.value);
                setPage(1);
              }}
              options={STATUS_OPTIONS}
            />
          </div>
        </div>

        {actionError && <Alert variant="error">{actionError}</Alert>}

        {items === null ? (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading school tours…
          </div>
        ) : loadError ? (
          <Alert variant="error" title="Tours unavailable">
            <p>{loadError}</p>
            <Button
              variant="outline"
              size="sm"
              className="mt-3"
              onClick={() => void load()}
            >
              Try again
            </Button>
          </Alert>
        ) : items.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No tour requests"
                description={
                  search || statusFilter
                    ? 'No tours match this search or filter.'
                    : 'Tour requests booked from the public school-tour page will appear here.'
                }
              />
            </CardContent>
          </Card>
        ) : (
          <>
            <div className="table-wrapper">
              <table className="table">
                <thead>
                  <tr>
                    <th>Parent</th>
                    <th>Contact</th>
                    <th>Preferred</th>
                    <th>Status</th>
                    <th>
                      <span className="sr-only">Actions</span>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {items.map((tour) => (
                    <tr key={tour.id}>
                      <td>
                        <button
                          type="button"
                          className="font-medium text-primary-700 hover:underline"
                          onClick={() => void openDetail(tour)}
                        >
                          {tour.parent_name}
                        </button>
                        {tour.created_at && (
                          <div className="text-xs text-neutral-500">
                            Requested {formatDate(tour.created_at)}
                          </div>
                        )}
                      </td>
                      <td>
                        <div>{tour.email ?? '—'}</div>
                        <div className="text-xs text-neutral-500">
                          {tour.phone ?? ''}
                        </div>
                      </td>
                      <td>{tourWhen(tour)}</td>
                      <td>
                        <Badge variant={statusVariant(tour.status)}>
                          {tour.status}
                        </Badge>
                      </td>
                      <td>
                        <div className="flex flex-wrap justify-end gap-2">
                          {tour.status === 'pending' && (
                            <Button
                              size="sm"
                              isLoading={busyId === tour.id}
                              onClick={() => void changeStatus(tour, 'confirmed')}
                            >
                              Confirm
                            </Button>
                          )}
                          {tour.status !== 'cancelled' &&
                            tour.status !== 'completed' && (
                              <Button
                                size="sm"
                                variant="outline"
                                disabled={busyId === tour.id}
                                onClick={() => startReschedule(tour)}
                              >
                                Reschedule
                              </Button>
                            )}
                          {tour.status === 'confirmed' && (
                            <Button
                              size="sm"
                              variant="outline"
                              isLoading={busyId === tour.id}
                              onClick={() => void changeStatus(tour, 'completed')}
                            >
                              Mark completed
                            </Button>
                          )}
                          {tour.status !== 'cancelled' &&
                            tour.status !== 'completed' && (
                              <Button
                                size="sm"
                                variant="ghost"
                                disabled={busyId === tour.id}
                                onClick={() => setConfirmCancel(tour)}
                              >
                                Cancel
                              </Button>
                            )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pager
              page={page}
              lastPage={lastPage}
              total={total}
              onPageChange={setPage}
              itemLabel="tours"
            />
          </>
        )}

        {/* Detail */}
        <Modal
          isOpen={detail !== null}
          onClose={() => setDetail(null)}
          title={detail ? `Tour — ${detail.parent_name}` : 'Tour'}
        >
          {detail && (
            <div className="space-y-4">
              {detailLoading && (
                <p className="flex items-center gap-2 text-sm text-neutral-500">
                  <Spinner /> Refreshing…
                </p>
              )}
              <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                <dt className="font-semibold text-neutral-700">Status</dt>
                <dd>
                  <Badge variant={statusVariant(detail.status)}>
                    {detail.status}
                  </Badge>
                </dd>
                <dt className="font-semibold text-neutral-700">Preferred</dt>
                <dd>{tourWhen(detail)}</dd>
                <dt className="font-semibold text-neutral-700">Email</dt>
                <dd>{detail.email ?? '—'}</dd>
                <dt className="font-semibold text-neutral-700">Phone</dt>
                <dd>{detail.phone ?? '—'}</dd>
                {detail.created_at && (
                  <>
                    <dt className="font-semibold text-neutral-700">Requested</dt>
                    <dd>{formatDate(detail.created_at)}</dd>
                  </>
                )}
              </dl>
              {detail.notes && (
                <div>
                  <h3 className="text-sm font-semibold text-neutral-700">
                    Parent notes
                  </h3>
                  <p className="mt-1 whitespace-pre-line text-sm text-neutral-600">
                    {detail.notes}
                  </p>
                </div>
              )}
              <div className="flex flex-wrap gap-2">
                {detail.status === 'pending' && (
                  <Button
                    size="sm"
                    isLoading={busyId === detail.id}
                    onClick={() => void changeStatus(detail, 'confirmed')}
                  >
                    Confirm tour
                  </Button>
                )}
                {detail.status !== 'cancelled' &&
                  detail.status !== 'completed' && (
                    <>
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => startReschedule(detail)}
                      >
                        Reschedule
                      </Button>
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setConfirmCancel(detail)}
                      >
                        Cancel tour
                      </Button>
                    </>
                  )}
              </div>
            </div>
          )}
        </Modal>

        {/* Cancel confirmation */}
        <Modal
          isOpen={confirmCancel !== null}
          onClose={() => setConfirmCancel(null)}
          title="Cancel this tour?"
          size="sm"
        >
          {confirmCancel && (
            <div className="space-y-4">
              <p className="text-sm text-neutral-600">
                Cancel the tour for {confirmCancel.parent_name} on{' '}
                {tourWhen(confirmCancel)}? The parent should be told
                separately if the school has not already contacted them.
              </p>
              <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={() => setConfirmCancel(null)}>
                  Keep tour
                </Button>
                <Button
                  variant="danger"
                  isLoading={busyId === confirmCancel.id}
                  onClick={() => void changeStatus(confirmCancel, 'cancelled')}
                >
                  Cancel tour
                </Button>
              </div>
            </div>
          )}
        </Modal>

        {/* Reschedule */}
        <Modal
          isOpen={reschedule !== null}
          onClose={() => setReschedule(null)}
          title={
            reschedule ? `Reschedule — ${reschedule.parent_name}` : 'Reschedule'
          }
        >
          {reschedule && (
            <form onSubmit={submitReschedule} className="space-y-4">
              {rescheduleError && (
                <Alert variant="error">{rescheduleError}</Alert>
              )}
              <p className="text-sm text-neutral-600">
                Currently {tourWhen(reschedule)}.
                {reschedule.status === 'pending'
                  ? ' Rescheduling also confirms the new slot.'
                  : ''}
              </p>
              <div className="grid gap-4 sm:grid-cols-2">
                <Input
                  label="New date"
                  type="date"
                  required
                  value={rescheduleForm.date}
                  onChange={(event) =>
                    setRescheduleForm((form) => ({
                      ...form,
                      date: event.target.value,
                    }))
                  }
                  error={
                    rescheduleFieldErrors.preferred_date ??
                    rescheduleFieldErrors.scheduled_date
                  }
                />
                <Input
                  label="New time (optional)"
                  type="time"
                  value={rescheduleForm.time}
                  onChange={(event) =>
                    setRescheduleForm((form) => ({
                      ...form,
                      time: event.target.value,
                    }))
                  }
                  error={
                    rescheduleFieldErrors.preferred_time ??
                    rescheduleFieldErrors.scheduled_time
                  }
                />
              </div>
              <div className="flex justify-end gap-2">
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => setReschedule(null)}
                >
                  Back
                </Button>
                <Button type="submit" isLoading={busyId === reschedule.id}>
                  Reschedule tour
                </Button>
              </div>
            </form>
          )}
        </Modal>
      </div>
    </AdminLayout>
  );
}
