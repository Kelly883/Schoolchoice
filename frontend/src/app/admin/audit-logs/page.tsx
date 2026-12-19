'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Button, Card, CardContent, EmptyState, Input, Spinner } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { settingsService, type AuditLogPage } from '@/lib/api/settings';

const PAGE_SIZE = 20;

export default function AuditLogsPage() {
  const [page, setPage] = useState<AuditLogPage | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [currentPage, setCurrentPage] = useState(1);

  const load = useCallback(
    async (pageNumber: number, filters: { search: string; dateFrom: string; dateTo: string }) => {
      setLoading(true);
      setError(null);
      try {
        setPage(
          await settingsService.auditLogs({
            search: filters.search || undefined,
            date_from: filters.dateFrom || undefined,
            date_to: filters.dateTo || undefined,
            page: pageNumber,
            per_page: PAGE_SIZE,
          })
        );
        setCurrentPage(pageNumber);
      } catch (err) {
        setError(parseApiError(err, 'Could not load audit logs.').message);
      } finally {
        setLoading(false);
      }
    },
    []
  );

  useEffect(() => {
    const run = async () => {
      await load(1, { search: '', dateFrom: '', dateTo: '' });
    };
    void run();
  }, [load]);

  function onFilter(event: FormEvent) {
    event.preventDefault();
    load(1, { search, dateFrom, dateTo });
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader title="Audit Logs" subtitle="Recorded sensitive actions across the school portal." />

        <Card>
          <CardContent className="pt-6">
            <form onSubmit={onFilter} className="grid sm:grid-cols-4 gap-3 items-end">
              <Input
                label="Search action or user"
                name="search"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="e.g. payments or admin@"
              />
              <Input
                label="From"
                name="date_from"
                type="date"
                value={dateFrom}
                onChange={(e) => setDateFrom(e.target.value)}
              />
              <Input
                label="To"
                name="date_to"
                type="date"
                value={dateTo}
                onChange={(e) => setDateTo(e.target.value)}
              />
              <Button type="submit" variant="outline">
                Filter
              </Button>
            </form>
          </CardContent>
        </Card>

        {loading && (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading audit logs…
          </div>
        )}

        {!loading && error && (
          <Alert variant="error" title="Audit logs unavailable">
            <p>{error}</p>
            <Button
              variant="outline"
              size="sm"
              className="mt-3"
              onClick={() => load(currentPage, { search, dateFrom, dateTo })}
            >
              Try again
            </Button>
          </Alert>
        )}

        {!loading && !error && page && (
          <Card>
            <CardContent className="pt-6">
              {page.data.length === 0 ? (
                <EmptyState
                  title="No audit logs"
                  description="No recorded actions match these filters yet."
                />
              ) : (
                <>
                  <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="text-left text-neutral-500 border-b border-neutral-200">
                          <th className="py-2 pr-4 font-medium">When</th>
                          <th className="py-2 pr-4 font-medium">Action</th>
                          <th className="py-2 pr-4 font-medium">User</th>
                          <th className="py-2 font-medium">IP address</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-neutral-100">
                        {page.data.map((log) => (
                          <tr key={log.id}>
                            <td className="py-3 pr-4 whitespace-nowrap text-neutral-600">
                              {new Date(log.created_at).toLocaleString('en-NG')}
                            </td>
                            <td className="py-3 pr-4 font-mono text-xs text-neutral-900">{log.action}</td>
                            <td className="py-3 pr-4 text-neutral-600">
                              {log.user ? `${log.user.name} (${log.user.role})` : 'System / guest'}
                            </td>
                            <td className="py-3 text-neutral-600">{log.ip_address ?? '—'}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <div className="flex items-center justify-between mt-4">
                    <span className="text-sm text-neutral-500">
                      Page {page.current_page} of {page.last_page} · {page.total} entries
                    </span>
                    <div className="flex gap-2">
                      <Button
                        variant="outline"
                        size="sm"
                        disabled={page.current_page <= 1}
                        onClick={() => load(page.current_page - 1, { search, dateFrom, dateTo })}
                      >
                        Previous
                      </Button>
                      <Button
                        variant="outline"
                        size="sm"
                        disabled={page.current_page >= page.last_page}
                        onClick={() => load(page.current_page + 1, { search, dateFrom, dateTo })}
                      >
                        Next
                      </Button>
                    </div>
                  </div>
                </>
              )}
            </CardContent>
          </Card>
        )}
      </div>
    </AdminLayout>
  );
}
