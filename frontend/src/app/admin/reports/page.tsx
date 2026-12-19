'use client';

import { useCallback, useEffect, useState } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
} from '@/components/ui';
import { useAuth, FULL_ADMIN_ROLES } from '@/lib/auth/AuthContext';
import { parseApiError } from '@/lib/api/errors';
import {
  reportsService,
  type AdmissionsReport,
  type AttendanceReport,
  type EnrollmentReport,
  type FeesReport,
} from '@/lib/api/reports';
import { formatMoney } from '@/lib/utils/money';
import { ErrorState, LoadingState } from '@/features/payments/ui';

function humanize(value: string): string {
  return value
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-lg bg-neutral-50 p-4">
      <div className="text-sm text-neutral-500">{label}</div>
      <div className="text-xl font-bold text-neutral-900">{value}</div>
    </div>
  );
}

export default function AdminReportsPage() {
  const { user } = useAuth();
  const role = user?.role ?? '';
  const isFullAdmin = (FULL_ADMIN_ROLES as readonly string[]).includes(role);
  const canEnrollment = isFullAdmin || role === 'admissions_officer';
  const canAdmissions = isFullAdmin || role === 'admissions_officer';
  const canFees = isFullAdmin || role === 'finance_officer';
  const canAttendance = isFullAdmin;

  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [appliedRange, setAppliedRange] = useState<{
    from?: string;
    to?: string;
  }>({});
  const [enrollment, setEnrollment] = useState<EnrollmentReport | null>(null);
  const [fees, setFees] = useState<FeesReport | null>(null);
  const [attendance, setAttendance] = useState<AttendanceReport | null>(null);
  const [admissions, setAdmissions] = useState<AdmissionsReport | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [actionError, setActionError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      // Only request sections this role is granted; the API 403s the
      // rest and a forbidden section must not blank the whole page.
      const [enrollmentData, feesData, attendanceData, admissionsData] =
        await Promise.all([
          canEnrollment ? reportsService.enrollment() : null,
          canFees ? reportsService.fees(appliedRange) : null,
          canAttendance ? reportsService.attendance(appliedRange) : null,
          canAdmissions ? reportsService.admissions(appliedRange) : null,
        ]);
      setEnrollment(enrollmentData);
      setFees(feesData);
      setAttendance(attendanceData);
      setAdmissions(admissionsData);
    } catch (err) {
      setError(parseApiError(err, 'Could not load reports.').message);
    } finally {
      setLoading(false);
    }
  }, [appliedRange, canAdmissions, canAttendance, canEnrollment, canFees]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function download(action: () => Promise<void>) {
    setActionError('');
    try {
      await action();
    } catch (err) {
      setActionError(parseApiError(err, 'Could not download the CSV.').message);
    }
  }

  const rangeLabel =
    appliedRange.from || appliedRange.to
      ? `${appliedRange.from ?? '…'} to ${appliedRange.to ?? '…'}`
      : 'all time';

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Reports"
          subtitle="Live aggregates from school records. Sections shown depend on your role."
        />
        {actionError && <Alert variant="error">{actionError}</Alert>}

        <Card>
          <CardContent>
            <form
              className="grid gap-4 md:grid-cols-4"
              onSubmit={(event) => {
                event.preventDefault();
                setAppliedRange({
                  from: from || undefined,
                  to: to || undefined,
                });
              }}
            >
              <Input
                label="From (fees, attendance, admissions)"
                name="report_from"
                type="date"
                value={from}
                onChange={(e) => setFrom(e.target.value)}
              />
              <Input
                label="To"
                name="report_to"
                type="date"
                value={to}
                onChange={(e) => setTo(e.target.value)}
              />
              <div className="flex items-end gap-2">
                <Button type="submit" variant="outline">
                  Apply range
                </Button>
                <Button
                  type="button"
                  variant="ghost"
                  onClick={() => {
                    setFrom('');
                    setTo('');
                    setAppliedRange({});
                  }}
                >
                  Clear
                </Button>
              </div>
              <p className="flex items-end pb-2 text-sm text-neutral-500">
                Showing: {rangeLabel}. Enrollment is always current.
              </p>
            </form>
          </CardContent>
        </Card>

        {loading ? (
          <Card>
            <CardContent>
              <LoadingState label="Loading reports…" />
            </CardContent>
          </Card>
        ) : error ? (
          <Card>
            <CardContent>
              <ErrorState message={error} onRetry={() => void load()} />
            </CardContent>
          </Card>
        ) : (
          <>
            {canEnrollment && enrollment && (
              <Card>
                <CardHeader>
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <CardTitle>Enrollment</CardTitle>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() =>
                        void download(() =>
                          reportsService.downloadEnrollmentCsv()
                        )
                      }
                    >
                      Download CSV
                    </Button>
                  </div>
                </CardHeader>
                <CardContent className="space-y-4">
                  <div className="grid gap-4 md:grid-cols-4">
                    <Stat
                      label="Active students"
                      value={String(enrollment.active_students)}
                    />
                    <Stat
                      label="Total students (all statuses)"
                      value={String(enrollment.total_students)}
                    />
                    <Stat
                      label="Active without a class"
                      value={String(enrollment.unassigned_active_students)}
                    />
                    <Stat
                      label="Active by gender"
                      value={
                        Object.entries(enrollment.active_by_gender)
                          .map(([gender, count]) => `${humanize(gender)}: ${count}`)
                          .join(' · ') || '—'
                      }
                    />
                  </div>
                  <p className="text-sm text-neutral-600">
                    By status:{' '}
                    {Object.entries(enrollment.by_status)
                      .map(([status, count]) => `${humanize(status)} ${count}`)
                      .join(' · ')}
                  </p>
                  {enrollment.by_class.every(
                    (row) => row.total_students === 0
                  ) ? (
                    <EmptyState
                      title="No students yet"
                      description="Enrollment by class will appear once students are added."
                    />
                  ) : (
                    <div className="table-wrapper">
                      <table className="table">
                        <thead>
                          <tr>
                            <th>Class</th>
                            <th>Active students</th>
                            <th>Total students</th>
                          </tr>
                        </thead>
                        <tbody>
                          {enrollment.by_class.map((row) => (
                            <tr key={row.class_id}>
                              <td>{row.class_name}</td>
                              <td>{row.active_students}</td>
                              <td>{row.total_students}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </CardContent>
              </Card>
            )}

            {canFees && fees && (
              <Card>
                <CardHeader>
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <CardTitle>Fees collected &amp; outstanding</CardTitle>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() =>
                        void download(() =>
                          reportsService.downloadFeesCsv(appliedRange)
                        )
                      }
                    >
                      Download CSV
                    </Button>
                  </div>
                </CardHeader>
                <CardContent className="space-y-4">
                  <div className="grid gap-4 md:grid-cols-4">
                    <Stat
                      label={`Billed (${fees.invoice_count} invoices)`}
                      value={formatMoney(fees.total_billed)}
                    />
                    <Stat
                      label="Collected"
                      value={formatMoney(fees.total_collected)}
                    />
                    <Stat
                      label="Outstanding"
                      value={formatMoney(fees.total_outstanding)}
                    />
                    <Stat
                      label="Collection rate"
                      value={
                        fees.collection_rate_percent === null
                          ? '—'
                          : `${fees.collection_rate_percent}%`
                      }
                    />
                    <Stat
                      label={`Overdue (${fees.overdue.invoice_count} invoices)`}
                      value={formatMoney(fees.overdue.outstanding)}
                    />
                    <Stat
                      label={`Successful payments (${fees.successful_payments.payment_count})`}
                      value={formatMoney(fees.successful_payments.gross)}
                    />
                    <Stat
                      label="Refunded"
                      value={formatMoney(fees.successful_payments.refunded)}
                    />
                    <Stat
                      label="Net payments"
                      value={formatMoney(fees.successful_payments.net)}
                    />
                  </div>
                  {fees.by_status.length === 0 ? (
                    <EmptyState
                      title="No invoices in this range"
                      description="Fee totals will appear once invoices are issued."
                    />
                  ) : (
                    <div className="table-wrapper">
                      <table className="table">
                        <thead>
                          <tr>
                            <th>Invoice status</th>
                            <th>Invoices</th>
                            <th>Billed</th>
                            <th>Collected</th>
                            <th>Outstanding</th>
                          </tr>
                        </thead>
                        <tbody>
                          {fees.by_status.map((row) => (
                            <tr key={row.status}>
                              <td>{humanize(row.status)}</td>
                              <td>{row.invoice_count}</td>
                              <td>{formatMoney(row.billed)}</td>
                              <td>{formatMoney(row.collected)}</td>
                              <td>{formatMoney(row.outstanding)}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </CardContent>
              </Card>
            )}

            {canAttendance && attendance && (
              <Card>
                <CardHeader>
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <CardTitle>Attendance summary</CardTitle>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() =>
                        void download(() =>
                          reportsService.downloadAttendanceCsv(appliedRange)
                        )
                      }
                    >
                      Download CSV
                    </Button>
                  </div>
                </CardHeader>
                <CardContent className="space-y-4">
                  <div className="grid gap-4 md:grid-cols-3">
                    <Stat
                      label="Records marked"
                      value={String(attendance.total_marked)}
                    />
                    <Stat
                      label="Attendance (present + late)"
                      value={
                        attendance.attendance_percentage === null
                          ? '—'
                          : `${attendance.attendance_percentage}%`
                      }
                    />
                    <Stat
                      label="By status"
                      value={Object.entries(attendance.by_status)
                        .map(([status, count]) => `${humanize(status)}: ${count}`)
                        .join(' · ')}
                    />
                  </div>
                  {attendance.by_class.length === 0 ? (
                    <EmptyState
                      title="No attendance marked in this range"
                      description="Attendance by class will appear once registers are marked."
                    />
                  ) : (
                    <div className="table-wrapper">
                      <table className="table">
                        <thead>
                          <tr>
                            <th>Class</th>
                            <th>Marked</th>
                            <th>Present or late</th>
                            <th>Attendance</th>
                          </tr>
                        </thead>
                        <tbody>
                          {attendance.by_class.map((row) => (
                            <tr key={row.class_id ?? 'none'}>
                              <td>{row.class_name}</td>
                              <td>{row.total_marked}</td>
                              <td>{row.attended}</td>
                              <td>
                                {row.attendance_percentage === null
                                  ? '—'
                                  : `${row.attendance_percentage}%`}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </CardContent>
              </Card>
            )}

            {canAdmissions && admissions && (
              <Card>
                <CardHeader>
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <CardTitle>Admissions funnel</CardTitle>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() =>
                        void download(() =>
                          reportsService.downloadAdmissionsCsv(appliedRange)
                        )
                      }
                    >
                      Download CSV
                    </Button>
                  </div>
                </CardHeader>
                <CardContent className="space-y-4">
                  <div className="grid gap-4 md:grid-cols-3">
                    <Stat
                      label="Applications"
                      value={String(admissions.total_applications)}
                    />
                    <Stat label="Enrolled" value={String(admissions.enrolled)} />
                    <Stat
                      label="Conversion to enrolled"
                      value={
                        admissions.conversion_rate_percent === null
                          ? '—'
                          : `${admissions.conversion_rate_percent}%`
                      }
                    />
                  </div>
                  <div className="table-wrapper">
                    <table className="table">
                      <thead>
                        <tr>
                          <th>Stage</th>
                          <th>Applications</th>
                        </tr>
                      </thead>
                      <tbody>
                        {Object.entries(admissions.funnel).map(
                          ([status, count]) => (
                            <tr key={status}>
                              <td>{humanize(status)}</td>
                              <td>{count}</td>
                            </tr>
                          )
                        )}
                      </tbody>
                    </table>
                  </div>
                  {admissions.by_desired_class.length > 0 && (
                    <div className="table-wrapper">
                      <table className="table">
                        <thead>
                          <tr>
                            <th>Desired class</th>
                            <th>Applications</th>
                            <th>Enrolled</th>
                          </tr>
                        </thead>
                        <tbody>
                          {admissions.by_desired_class.map((row) => (
                            <tr key={row.class_id ?? 'none'}>
                              <td>{row.class_name}</td>
                              <td>{row.applications}</td>
                              <td>{row.enrolled}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </CardContent>
              </Card>
            )}
          </>
        )}
      </div>
    </AdminLayout>
  );
}
