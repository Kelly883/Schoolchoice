'use client';

import { useCallback, useEffect, useState } from 'react';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Badge,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  attendanceService,
  type ParentAttendance,
} from '@/lib/api/attendance';
import { ErrorState, LoadingState } from '@/features/payments/ui';

function statusVariant(status: string): 'success' | 'warning' | 'error' | 'neutral' {
  if (status === 'present') return 'success';
  if (status === 'late') return 'warning';
  if (status === 'absent') return 'error';
  return 'neutral';
}

export default function ParentAttendancePage() {
  const [data, setData] = useState<ParentAttendance[] | null>(null);
  const [error, setError] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      setData(
        await attendanceService.parentAttendance({
          from: from || undefined,
          to: to || undefined,
        })
      );
    } catch (err) {
      setError(parseApiError(err, 'Could not load attendance.').message);
      setData([]);
    }
  }, [from, to]);

  useEffect(() => {
    const run = async () => { await load(); };
    void run();
  }, [load]);

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Attendance"
          subtitle="Your children's attendance record and summary."
        />

        <Card>
          <CardContent>
            <div className="grid gap-4 md:grid-cols-2">
              <Input
                label="From"
                name="attendance_from"
                type="date"
                value={from}
                onChange={(e) => setFrom(e.target.value)}
              />
              <Input
                label="To"
                name="attendance_to"
                type="date"
                value={to}
                onChange={(e) => setTo(e.target.value)}
              />
            </div>
          </CardContent>
        </Card>

        {data === null ? (
          <Card>
            <CardContent>
              <LoadingState label="Loading attendance…" />
            </CardContent>
          </Card>
        ) : error ? (
          <Card>
            <CardContent>
              <ErrorState message={error} onRetry={() => void load()} />
            </CardContent>
          </Card>
        ) : data.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No children linked"
                description="No child is linked to your account yet. Please contact the school office."
              />
            </CardContent>
          </Card>
        ) : (
          data.map(({ student, summary, records }) => (
            <Card key={student.id}>
              <CardHeader>
                <CardTitle>
                  {student.name}
                  {student.class
                    ? ` · ${student.class.section ? `${student.class.name} ${student.class.section}` : student.class.name}`
                    : ''}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                {summary.total_marked === 0 ? (
                  <EmptyState
                    title="No attendance marked yet"
                    description="Attendance will appear here once the school marks the register."
                  />
                ) : (
                  <>
                    <p className="text-sm">
                      <strong>{summary.attendance_percentage}%</strong> attendance over{' '}
                      {summary.total_marked} marked day(s) — present{' '}
                      {summary.counts.present}, late {summary.counts.late}, absent{' '}
                      {summary.counts.absent}, excused {summary.counts.excused}.
                    </p>
                    <div className="table-wrapper">
                      <table className="table">
                        <thead>
                          <tr>
                            <th>Date</th>
                            <th>Status</th>
                          </tr>
                        </thead>
                        <tbody>
                          {records.map((record) => (
                            <tr key={record.id}>
                              <td>{record.date}</td>
                              <td>
                                <Badge variant={statusVariant(record.status)}>
                                  {record.status}
                                </Badge>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  </>
                )}
              </CardContent>
            </Card>
          ))
        )}
      </div>
    </ParentLayout>
  );
}
