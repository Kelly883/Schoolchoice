'use client';

import { useCallback, useEffect, useState } from 'react';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Card,
  CardContent,
  EmptyState,
  Input,
  Spinner,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { formatDate } from '@/lib/utils/money';
import {
  studentService,
  type StudentAttendanceRecord,
  type StudentAttendanceSummary,
} from '@/lib/api/student';

function statusVariant(
  status: string
): 'success' | 'warning' | 'error' | 'neutral' {
  if (status === 'present') return 'success';
  if (status === 'late') return 'warning';
  if (status === 'absent') return 'error';
  return 'neutral';
}

export default function StudentAttendancePage() {
  const [summary, setSummary] = useState<StudentAttendanceSummary | null>(
    null
  );
  const [records, setRecords] = useState<StudentAttendanceRecord[] | null>(
    null
  );
  const [loadError, setLoadError] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');

  const load = useCallback(async () => {
    try {
      const data = await studentService.attendance({
        from: from || undefined,
        to: to || undefined,
      });
      setSummary(data.summary);
      setRecords(data.records);
      setLoadError('');
    } catch (err) {
      setSummary(null);
      setRecords(null);
      setLoadError(
        parseApiError(err, 'Could not load your attendance.').message
      );
    }
  }, [from, to]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Attendance"
        subtitle="Your attendance record and summary."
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

      {loadError && (
        <Alert variant="error">
          {loadError}{' '}
          <button type="button" className="underline" onClick={() => void load()}>
            Retry
          </button>
        </Alert>
      )}

      {records === null && !loadError ? (
        <div className="flex items-center gap-3 py-6">
          <Spinner /> <span>Loading attendance…</span>
        </div>
      ) : records !== null ? (
        <Card>
          <CardContent className="space-y-4">
            {!summary || summary.total === 0 ? (
              <EmptyState
                title="No attendance marked yet"
                description="Attendance will appear here once the school marks the register."
              />
            ) : (
              <>
                <p className="text-sm">
                  <strong>
                    {summary.percentage !== null
                      ? `${summary.percentage}%`
                      : '—'}
                  </strong>{' '}
                  attendance over {summary.total} marked day(s) — present{' '}
                  {summary.present}, late {summary.late}, absent{' '}
                  {summary.absent}, excused {summary.excused}.
                </p>
                {records.length > 0 && (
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
                            <td>{formatDate(record.date)}</td>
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
                )}
              </>
            )}
          </CardContent>
        </Card>
      ) : null}
    </div>
  );
}
