'use client';

import { Suspense, useCallback, useEffect, useMemo, useState } from 'react';
import { useSearchParams } from 'next/navigation';
import { TeacherLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
  Select,
  Spinner,
} from '@/components/ui';
import { cn } from '@/lib/utils/cn';
import { parseApiError } from '@/lib/api/errors';
import {
  teacherService,
  type AttendanceStatus,
  type AttendanceSummaryRow,
  type RosterEntry,
  type TeacherClass,
} from '@/lib/api/teacher';

const STATUSES: { value: AttendanceStatus; label: string }[] = [
  { value: 'present', label: 'Present' },
  { value: 'absent', label: 'Absent' },
  { value: 'late', label: 'Late' },
  { value: 'excused', label: 'Excused' },
];

function todayString(): string {
  const now = new Date();
  const local = new Date(now.getTime() - now.getTimezoneOffset() * 60000);
  return local.toISOString().slice(0, 10);
}

function TeacherAttendanceContent() {
  const searchParams = useSearchParams();
  const initialClassId = searchParams.get('class_id') ?? '';

  const [classes, setClasses] = useState<TeacherClass[] | null>(null);
  const [classId, setClassId] = useState(initialClassId);
  const [date, setDate] = useState(todayString());
  const [roster, setRoster] = useState<RosterEntry[] | null>(null);
  const [marks, setMarks] = useState<Record<number, AttendanceStatus>>({});
  const [summary, setSummary] = useState<AttendanceSummaryRow[] | null>(null);
  const [loadingRoster, setLoadingRoster] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [saved, setSaved] = useState(false);

  const loadClasses = useCallback(async () => {
    try {
      const mine = await teacherService.myClasses();
      setClasses(mine);
      setClassId((current) =>
        current && mine.some((c) => String(c.id) === current)
          ? current
          : mine[0]
            ? String(mine[0].id)
            : ''
      );
    } catch (err) {
      setClasses(null);
      setError(parseApiError(err, 'Could not load your classes.').message);
    }
  }, []);

  const loadSummary = useCallback(async () => {
    try {
      setSummary(await teacherService.attendanceSummary());
    } catch {
      setSummary(null);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await Promise.all([loadClasses(), loadSummary()]);
    };
    void run();
  }, [loadClasses, loadSummary]);

  const loadRoster = useCallback(async () => {
    if (!classId || !date) {
      setRoster(null);
      return;
    }
    setLoadingRoster(true);
    setSaved(false);
    try {
      const data = await teacherService.attendanceRoster(Number(classId), date);
      setRoster(data.students);
      const initial: Record<number, AttendanceStatus> = {};
      for (const entry of data.students) {
        if (entry.status) initial[entry.student_id] = entry.status;
      }
      setMarks(initial);
      setError('');
    } catch (err) {
      setRoster(null);
      setError(parseApiError(err, 'Could not load the register.').message);
    } finally {
      setLoadingRoster(false);
    }
  }, [classId, date]);

  useEffect(() => {
    const run = async () => {
      await loadRoster();
    };
    void run();
  }, [loadRoster]);

  const markedCount = useMemo(
    () => (roster ? roster.filter((s) => marks[s.student_id]).length : 0),
    [roster, marks]
  );

  async function onSave() {
    if (!roster || !classId) return;
    const records = roster
      .filter((s) => marks[s.student_id])
      .map((s) => ({ student_id: s.student_id, status: marks[s.student_id] }));
    if (records.length === 0) {
      setError('Mark at least one student before saving.');
      return;
    }
    setSaving(true);
    setSaved(false);
    setError('');
    try {
      await teacherService.markAttendance(Number(classId), date, records);
      setSaved(true);
      await Promise.all([loadRoster(), loadSummary()]);
      setSaved(true);
    } catch (err) {
      setError(parseApiError(err, 'Could not save attendance.').message);
    } finally {
      setSaving(false);
    }
  }

  function markAllPresent() {
    if (!roster) return;
    const next: Record<number, AttendanceStatus> = {};
    for (const entry of roster) next[entry.student_id] = 'present';
    setMarks(next);
    setSaved(false);
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Attendance"
        subtitle="Mark the register for your classes. Saving again for the same date updates the marks."
      />
      {error && <Alert variant="error">{error}</Alert>}
      {saved && <Alert variant="success">Attendance saved.</Alert>}

      <Card>
        <CardContent>
          {classes === null && !error ? (
            <div className="flex items-center gap-3 py-4">
              <Spinner /> <span>Loading your classes…</span>
            </div>
          ) : classes !== null && classes.length === 0 ? (
            <EmptyState
              title="No classes assigned"
              description="You can mark attendance once a class is assigned to you."
            />
          ) : (
            <>
              <div className="grid gap-4 sm:grid-cols-2">
                <Select
                  label="Class"
                  name="class_id"
                  value={classId}
                  onChange={(e) => setClassId(e.target.value)}
                  options={(classes ?? []).map((c) => ({
                    value: String(c.id),
                    label: c.is_form_class ? `${c.name} (form class)` : c.name,
                  }))}
                />
                <Input
                  label="Date"
                  name="date"
                  type="date"
                  value={date}
                  max={todayString()}
                  onChange={(e) => setDate(e.target.value)}
                />
              </div>

              {loadingRoster ? (
                <div className="flex items-center gap-3 py-6">
                  <Spinner /> <span>Loading register…</span>
                </div>
              ) : roster !== null && roster.length === 0 ? (
                <EmptyState
                  title="No students in this class"
                  description="Active students assigned to this class will appear here."
                />
              ) : roster !== null ? (
                <>
                  <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <p className="text-sm text-neutral-600">
                      {markedCount} of {roster.length} marked
                    </p>
                    <Button type="button" variant="secondary" onClick={markAllPresent}>
                      Mark all present
                    </Button>
                  </div>
                  <ul className="mt-2 divide-y divide-neutral-100">
                    {roster.map((entry) => (
                      <li
                        key={entry.student_id}
                        className="flex flex-wrap items-center justify-between gap-3 py-3"
                      >
                        <div>
                          <p className="font-medium text-neutral-900">{entry.name}</p>
                          <p className="text-sm text-neutral-500">{entry.admission_number}</p>
                        </div>
                        <div className="flex flex-wrap gap-1" role="group" aria-label={`Attendance for ${entry.name}`}>
                          {STATUSES.map((status) => {
                            const active = marks[entry.student_id] === status.value;
                            return (
                              <button
                                key={status.value}
                                type="button"
                                aria-pressed={active}
                                onClick={() => {
                                  setMarks((prev) => ({
                                    ...prev,
                                    [entry.student_id]: status.value,
                                  }));
                                  setSaved(false);
                                }}
                                className={cn(
                                  'rounded-full border px-3 py-1 text-sm transition-colors',
                                  active
                                    ? 'border-primary-600 bg-primary-600 text-white'
                                    : 'border-neutral-300 text-neutral-600 hover:bg-neutral-100'
                                )}
                              >
                                {status.label}
                              </button>
                            );
                          })}
                        </div>
                      </li>
                    ))}
                  </ul>
                  <div className="mt-4 flex justify-end">
                    <Button type="button" onClick={() => void onSave()} isLoading={saving}>
                      Save attendance
                    </Button>
                  </div>
                </>
              ) : null}
            </>
          )}
        </CardContent>
      </Card>

      {summary !== null && summary.length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle>Attendance summary (current term)</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b border-neutral-200 text-left text-neutral-500">
                    <th className="py-2 pr-4 font-medium">Class</th>
                    <th className="py-2 pr-4 font-medium">Days marked</th>
                    <th className="py-2 pr-4 font-medium">Present</th>
                    <th className="py-2 pr-4 font-medium">Absent</th>
                    <th className="py-2 pr-4 font-medium">Late</th>
                    <th className="py-2 pr-4 font-medium">Excused</th>
                    <th className="py-2 font-medium">Attendance</th>
                  </tr>
                </thead>
                <tbody>
                  {summary.map((row) => (
                    <tr key={row.class_id} className="border-b border-neutral-100 last:border-0">
                      <td className="py-2 pr-4 font-medium text-neutral-900">{row.class_name}</td>
                      <td className="py-2 pr-4 text-neutral-600">{row.days_marked}</td>
                      <td className="py-2 pr-4 text-neutral-600">{row.counts.present}</td>
                      <td className="py-2 pr-4 text-neutral-600">{row.counts.absent}</td>
                      <td className="py-2 pr-4 text-neutral-600">{row.counts.late}</td>
                      <td className="py-2 pr-4 text-neutral-600">{row.counts.excused}</td>
                      <td className="py-2">
                        {row.attendance_percentage !== null ? (
                          <Badge variant={row.attendance_percentage >= 90 ? 'success' : 'warning'}>
                            {row.attendance_percentage}%
                          </Badge>
                        ) : (
                          '—'
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      )}
    </div>
  );
}

export default function TeacherAttendancePage() {
  return (
    <TeacherLayout>
      <Suspense
        fallback={
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading attendance…</span>
          </div>
        }
      >
        <TeacherAttendanceContent />
      </Suspense>
    </TeacherLayout>
  );
}
