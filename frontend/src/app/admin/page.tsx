'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, Spinner } from '@/components/ui';
import { dashboardService, type AdminDashboard } from '@/lib/api/dashboard';
import { parseApiError } from '@/lib/api/errors';
import { formatDate, formatMoney } from '@/lib/utils/money';

function MetricCard({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <Card>
      <CardContent className="pt-6">
        <div className="text-sm text-neutral-500">{label}</div>
        <div className="text-2xl font-bold text-neutral-900">{value}</div>
        {hint && <div className="text-xs text-neutral-500 mt-1">{hint}</div>}
      </CardContent>
    </Card>
  );
}

export default function AdminDashboardPage() {
  const [data, setData] = useState<AdminDashboard | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      setData(await dashboardService.admin());
    } catch (err) {
      setError(parseApiError(err, 'Could not load the dashboard.').message);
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

  const attendance = data?.attendance_today;

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader title="Admin Dashboard" subtitle="Live figures from the school database." />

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
              <MetricCard
                label="Total Students"
                value={String(data.total_students)}
                hint={`${data.active_students} active`}
              />
              <MetricCard label="Teachers" value={String(data.total_teachers)} />
              <MetricCard label="Pending Applications" value={String(data.pending_applications)} />
              <MetricCard label="Fees Collected" value={formatMoney(data.fees_collected)} />
              <MetricCard label="Outstanding Fees" value={formatMoney(data.outstanding_fees)} />
              <MetricCard
                label="Attendance Today"
                value={
                  attendance && attendance.percentage_present !== null
                    ? `${attendance.percentage_present}%`
                    : 'Not marked yet'
                }
                hint={
                  attendance && attendance.total_marked > 0
                    ? `${attendance.present} present, ${attendance.late} late, ${attendance.absent} absent of ${attendance.total_marked} marked`
                    : 'No attendance has been recorded today'
                }
              />
            </div>

            <Card>
              <CardHeader>
                <CardTitle>Recent Pending Applications</CardTitle>
              </CardHeader>
              <CardContent>
                {data.recent_applications.length === 0 ? (
                  <EmptyState
                    title="No pending applications"
                    description="New admission applications awaiting review will appear here."
                  />
                ) : (
                  <ul className="divide-y divide-neutral-100">
                    {data.recent_applications.map((application) => (
                      <li key={application.id} className="py-3 flex items-center justify-between gap-4">
                        <div>
                          <div className="font-medium text-neutral-900">{application.child_name}</div>
                          <div className="text-sm text-neutral-500">
                            {application.application_number} · applied by {application.applicant_name} ·{' '}
                            {formatDate(application.created_at)}
                          </div>
                        </div>
                        <Link href="/admin/admissions" className="text-sm font-medium text-primary-600 hover:underline">
                          Review
                        </Link>
                      </li>
                    ))}
                  </ul>
                )}
              </CardContent>
            </Card>
          </>
        )}
      </div>
    </AdminLayout>
  );
}
