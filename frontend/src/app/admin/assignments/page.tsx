'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Card,
  CardContent,
  EmptyState,
  Pager,
  SearchBar,
  Select,
  Spinner,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  assignmentsService,
  formatScore,
  type Assignment,
} from '@/lib/api/assignments';
import {
  AssignmentStatusBadge,
  DueLabel,
} from '@/features/assignments/ui';

export default function AdminAssignmentsPage() {
  const [items, setItems] = useState<Assignment[] | null>(null);
  const [loadError, setLoadError] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      const result = await assignmentsService.adminListPage({
        search: search || undefined,
        status: statusFilter || undefined,
        page,
        per_page: 20,
      });
      setItems(result.items);
      setLastPage(result.lastPage);
      setTotal(result.total);
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(parseApiError(err, 'Could not load assignments.').message);
    }
  }, [search, statusFilter, page]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  const statuses = useMemo(
    () => [...new Set((items ?? []).map((item) => item.status).filter(Boolean))],
    [items]
  );
  const visible = (items ?? []).filter(
    (item) => !statusFilter || item.status === statusFilter
  );

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Assignments"
          subtitle="Every assignment set across the school. Teachers manage their own assignments; this view is read-only."
        />
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        <SearchBar
          value={search}
          onSearch={(term) => {
            setSearch(term);
            setPage(1);
          }}
          placeholder="Search by title, class, subject or teacher"
        />

        {items === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading assignments…</span>
          </div>
        ) : items !== null && items.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title={search ? "No assignments match your search" : "No assignments yet"}
                description="Assignments set by teachers will appear here."
              />
            </CardContent>
          </Card>
        ) : items !== null ? (
          <>
            <Card>
              <CardContent>
                <div className="grid gap-4 md:grid-cols-3">
                  <Select
                    label="Status"
                    name="status"
                    value={statusFilter}
                    onChange={(e) => { setStatusFilter(e.target.value); setPage(1); }}
                    options={statuses.map((status) => ({
                      value: status,
                      label:
                        status.charAt(0).toUpperCase() + status.slice(1),
                    }))}
                    placeholder="All statuses"
                  />
                </div>
                <p className="mt-3 text-sm text-neutral-500">
                  Showing {visible.length} of {items.length} assignment(s).
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                {visible.length === 0 ? (
                  <EmptyState
                    title="No assignments with this status"
                    description="Try a different status filter."
                  />
                ) : (
                  <div className="table-wrapper">
                    <table className="table">
                      <thead>
                        <tr>
                          <th>Title</th>
                          <th>Class</th>
                          <th>Subject</th>
                          <th>Teacher</th>
                          <th>Due</th>
                          <th>Max score</th>
                          <th>Submissions</th>
                          <th>Status</th>
                        </tr>
                      </thead>
                      <tbody>
                        {visible.map((assignment) => (
                          <tr key={assignment.id}>
                            <td>{assignment.title}</td>
                            <td>{assignment.class_name ?? '—'}</td>
                            <td>{assignment.subject_name ?? '—'}</td>
                            <td>{assignment.teacher_name ?? '—'}</td>
                            <td>
                              <DueLabel assignment={assignment} />
                            </td>
                            <td>{formatScore(assignment.max_score)}</td>
                            <td>{assignment.submissions_count ?? '—'}</td>
                            <td>
                              <AssignmentStatusBadge
                                status={assignment.status}
                              />
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </CardContent>
            </Card>
            <Pager
              page={page}
              lastPage={lastPage}
              total={total}
              onPageChange={setPage}
              itemLabel="assignments"
            />
          </>
        ) : null}
      </div>
    </AdminLayout>
  );
}
