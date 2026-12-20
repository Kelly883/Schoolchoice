'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, Spinner } from '@/components/ui';
import { dashboardService, type AdminDashboard } from '@/lib/api/dashboard';
import { parseApiError } from '@/lib/api/errors';
import { formatDate, formatMoney } from '@/lib/utils/money';

function MetricCard({
  label,
  value,
  hint,
  href,
}: {
  label: string;
  value: string;
  hint?: string;
  href?: string;
}) {
  const body = (
    <CardContent className="pt-6">
      <div className="text-sm text-neutral-500">{label}</div>
      <div className="text-2xl font-bold text-neutral-900">{value}</div>
      {hint && <div className="text-xs text-neutral-500 mt-1">{hint}</div>}
    </CardContent>
  );
  if (!href) return <Card>{body}</Card>;
  return (
    <Card className="transition-shadow hover:shadow-md">
      <Link href={href} aria-label={`${label}: ${value}`} className="block">
        {body}
      </Link>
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
              {typeof data.new_enquiries === 'number' && (
                <MetricCard
                  label="New Enquiries"
                  value={String(data.new_enquiries)}
                  hint="Contact-form messages awaiting attention"
                  href="/admin/enquiries"
                />
              )}
              {typeof data.pending_tours === 'number' && (
                <MetricCard
                  label="Pending School Tours"
                  value={String(data.pending_tours)}
                  hint="Tour requests awaiting confirmation"
                  href="/admin/tours"
                />
              )}
              {typeof data.unread_messages === 'number' && (
                <MetricCard
                  label="Unread Messages"
                  value={String(data.unread_messages)}
                  href="/admin/messages"
                />
              )}
              {typeof data.upcoming_events_count === 'number' && (
                <MetricCard
                  label="Upcoming Events"
                  value={String(data.upcoming_events_count)}
                  href="/admin/events"
                />
              )}
              {typeof data.applications_in_queue === 'number' && (
                <MetricCard
                  label="Applications in Queue"
                  value={String(data.applications_in_queue)}
                  href="/admin/admissions"
                />
              )}
              {typeof data.active_teachers === 'number' && (
                <MetricCard
                  label="Active Teachers"
                  value={String(data.active_teachers)}
                  href="/admin/teachers"
                />
              )}
              {data.outstanding_school_fees != null && (
                <MetricCard
                  label="Outstanding School Fees"
                  value={formatMoney(data.outstanding_school_fees)}
                  href="/admin/fees"
                />
              )}
              {data.outstanding_application_fees != null && (
                <MetricCard
                  label="Outstanding Application Fees"
                  value={formatMoney(data.outstanding_application_fees)}
                  href="/admin/admissions"
                />
              )}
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
