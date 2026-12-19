'use client';

import { useCallback, useEffect, useState } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Badge, Card, CardContent, EmptyState, Input, Select } from '@/components/ui';
import { admissionsService } from '@/lib/api/admissions';
import { parseApiError } from '@/lib/api/errors';
import { formatDate } from '@/lib/utils/money';
import { ErrorState, LoadingState, Pagination } from '@/features/payments/ui';
import type { Application } from '@/types';

const STATUS_OPTIONS: { value: Application['status']; label: string }[] = [
  { value: 'pending', label: 'Pending' },
  { value: 'under_review', label: 'Under review' },
  { value: 'approved', label: 'Approved' },
  { value: 'rejected', label: 'Rejected' },
  { value: 'waitlisted', label: 'Waitlisted' },
];

function statusVariant(status: Application['status']) {
  switch (status) {
    case 'approved':
      return 'success' as const;
    case 'rejected':
      return 'error' as const;
    case 'under_review':
    case 'waitlisted':
      return 'warning' as const;
    default:
      return 'neutral' as const;
  }
}

export default function AdmissionsPage() {
  const [applications, setApplications] = useState<Application[] | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [statusFilter, setStatusFilter] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [updatingId, setUpdatingId] = useState<number | null>(null);
  const [actionError, setActionError] = useState('');

  const load = useCallback(
    async (targetPage: number, status: string, term: string) => {
      setLoading(true);
      setError('');
      try {
        const result = await admissionsService.listApplications({
          page: targetPage,
          ...(status ? { status } : {}),
          ...(term.trim() ? { search: term.trim() } : {}),
        });
        setApplications(result.items);
        setLastPage(result.lastPage);
        setTotal(result.total);
        setPage(result.currentPage ?? targetPage);
      } catch (err) {
        setApplications(null);
        setError(parseApiError(err, 'Could not load applications.').message);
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

  const changeStatus = async (application: Application, status: Application['status']) => {
    if (status === application.status) return;
    setUpdatingId(application.id);
    setActionError('');
    try {
      const updated = await admissionsService.updateApplicationStatus(
        application.id,
        status
      );
      setApplications((current) =>
        current?.map((item) => (item.id === updated.id ? { ...item, ...updated } : item)) ??
        current
      );
    } catch (err) {
      setActionError(
        parseApiError(err, 'Could not update this application.').message
      );
    } finally {
      setUpdatingId(null);
    }
  };

  const hasFilters = statusFilter !== '' || search.trim() !== '';

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Admissions"
          subtitle="Admission applications submitted through the public site."
        />
        <Card>
          <CardContent>
            <form
              className="mb-4 grid gap-3 sm:grid-cols-2"
              onSubmit={(e) => {
                e.preventDefault();
                void load(1, statusFilter, search);
              }}
            >
              <Select
                id="application-status-filter"
                label="Status"
                placeholder="All statuses"
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  void load(1, e.target.value, search);
                }}
                options={STATUS_OPTIONS}
              />
              <Input
                id="application-search"
                label="Search"
                placeholder="Child, applicant or application number"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </form>

            {actionError && (
              <p className="error-text mb-4" role="alert">
                {actionError}
              </p>
            )}
            {loading && applications === null && (
              <LoadingState label="Loading applications…" />
            )}
            {error && (
              <ErrorState
                message={error}
                onRetry={() => void load(page, statusFilter, search)}
              />
            )}
            {!error && applications !== null && applications.length === 0 && !loading && (
              <EmptyState
                title="No applications"
                description={
                  hasFilters
                    ? 'No applications match the current filters.'
                    : 'Admission applications will appear here once submitted.'
                }
              />
            )}
            {applications !== null && applications.length > 0 && (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Child</th>
                        <th>Applicant</th>
                        <th>Application</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Update status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {applications.map((application) => (
                        <tr key={application.id}>
                          <td className="font-medium text-neutral-900">
                            {application.child_name}
                          </td>
                          <td>
                            <div>{application.applicant_name}</div>
                            <div className="text-neutral-500">
                              {application.applicant_email}
                            </div>
                          </td>
                          <td>{application.application_number}</td>
                          <td>{formatDate(application.submitted_at)}</td>
                          <td>
                            <Badge variant={statusVariant(application.status)}>
                              {STATUS_OPTIONS.find((o) => o.value === application.status)
                                ?.label ?? application.status}
                            </Badge>
                          </td>
                          <td>
                            <Select
                              id={`application-status-${application.id}`}
                              aria-label={`Update status for ${application.child_name}`}
                              value={application.status}
                              disabled={updatingId === application.id}
                              onChange={(e) =>
                                void changeStatus(
                                  application,
                                  e.target.value as Application['status']
                                )
                              }
                              options={STATUS_OPTIONS}
                            />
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
                  onPageChange={(target) => void load(target, statusFilter, search)}
                />
              </>
            )}
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
