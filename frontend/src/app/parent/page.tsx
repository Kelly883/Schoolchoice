'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Badge, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, Spinner } from '@/components/ui';
import { dashboardService, type ParentDashboard } from '@/lib/api/dashboard';
import { parseApiError } from '@/lib/api/errors';
import { formatDate, formatMoney } from '@/lib/utils/money';

export default function ParentDashboardPage() {
  const [data, setData] = useState<ParentDashboard | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      setData(await dashboardService.parent());
    } catch (err) {
      setError(parseApiError(err, 'Could not load your dashboard.').message);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Parent Dashboard"
          subtitle="Welcome back! Here's an overview of your children's school activities."
        />

        {loading && (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading dashboard…
          </div>
        )}

        {!loading && error && (
          <Alert variant="error" title="Dashboard unavailable">
            <p>{error}</p>
            <Button variant="outline" size="sm" className="mt-3" onClick={load}>
              Try again
            </Button>
          </Alert>
        )}

        {!loading && !error && data && (
          <>
            <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-4">
              <Card>
                <CardContent className="pt-6">
                  <div className="text-sm text-neutral-500">Children</div>
                  <div className="text-2xl font-bold text-neutral-900">{data.children_count}</div>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="pt-6">
                  <div className="text-sm text-neutral-500">Outstanding Fees</div>
                  <div className="text-2xl font-bold text-neutral-900">
                    {formatMoney(data.outstanding_balance)}
                  </div>
                  <div className="text-xs text-neutral-500 mt-1">
                    {data.unpaid_invoices_count} unpaid invoice{data.unpaid_invoices_count === 1 ? '' : 's'}
                  </div>
                </CardContent>
              </Card>
              <Card>
                <CardContent className="pt-6">
                  <div className="text-sm text-neutral-500">Announcements</div>
                  <div className="text-2xl font-bold text-neutral-900">{data.announcements.length}</div>
                  <div className="text-xs text-neutral-500 mt-1">Latest for parents</div>
                </CardContent>
              </Card>
            </div>

            <Card>
              <CardHeader>
                <CardTitle>My Children</CardTitle>
              </CardHeader>
              <CardContent>
                {data.children.length === 0 ? (
                  <EmptyState
                    title="No children linked yet"
                    description="Once the school links your children to your account, they will appear here."
                  />
                ) : (
                  <ul className="divide-y divide-neutral-100">
                    {data.children.map((child) => (
                      <li key={child.id} className="py-3 flex items-center justify-between gap-4">
                        <div>
                          <div className="font-medium text-neutral-900">
                            {child.first_name} {child.last_name}
                          </div>
                          <div className="text-sm text-neutral-500">
                            {child.admission_number}
                            {child.class_name ? ` · ${child.class_name}` : ' · No class assigned'}
                          </div>
                        </div>
                        <Badge variant={child.status === 'active' ? 'success' : 'neutral'}>{child.status}</Badge>
                      </li>
                    ))}
                  </ul>
                )}
              </CardContent>
            </Card>

            <div className="grid lg:grid-cols-2 gap-4">
              <Card>
                <CardHeader>
                  <CardTitle>Recent Announcements</CardTitle>
                </CardHeader>
                <CardContent>
                  {data.announcements.length === 0 ? (
                    <EmptyState
                      title="No announcements"
                      description="There are no announcements at the moment."
                    />
                  ) : (
                    <ul className="space-y-4">
                      {data.announcements.map((announcement) => (
                        <li key={announcement.id}>
                          <div className="flex items-center gap-2">
                            <span className="font-medium text-neutral-900">{announcement.title}</span>
                            {announcement.is_pinned && <Badge variant="primary">Pinned</Badge>}
                          </div>
                          <p className="text-sm text-neutral-600 mt-1 line-clamp-3">{announcement.content}</p>
                          <div className="text-xs text-neutral-500 mt-1">{formatDate(announcement.published_at)}</div>
                        </li>
                      ))}
                    </ul>
                  )}
                </CardContent>
              </Card>

              <Card>
                <CardHeader>
                  <CardTitle>Recent Published Results</CardTitle>
                </CardHeader>
                <CardContent>
                  {data.recent_results.length === 0 ? (
                    <EmptyState
                      title="No published results yet"
                      description="Results will appear here once the school publishes them."
                    />
                  ) : (
                    <ul className="divide-y divide-neutral-100">
                      {data.recent_results.map((result) => (
                        <li key={result.id} className="py-3 flex items-center justify-between gap-4">
                          <div>
                            <div className="font-medium text-neutral-900">
                              {result.subject_name ?? 'Subject'}
                              {result.grade ? ` — ${result.grade}` : ''}
                              {result.score ? ` (${result.score})` : ''}
                            </div>
                            <div className="text-sm text-neutral-500">
                              {result.student_name} · {formatDate(result.published_at)}
                            </div>
                          </div>
                          <Link href="/parent/results" className="text-sm font-medium text-primary-600 hover:underline">
                            View
                          </Link>
                        </li>
                      ))}
                    </ul>
                  )}
                </CardContent>
              </Card>
            </div>
          </>
        )}
      </div>
    </ParentLayout>
  );
}
