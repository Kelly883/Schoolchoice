'use client';

import { useCallback, useEffect, useState } from 'react';
import { AdminLayout } from '@/components/layout';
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
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  attendanceService,
  ATTENDANCE_STATUSES,
  type AttendanceRecord,
  type AttendanceStatus,
  type RosterEntry,
} from '@/lib/api/attendance';
import { peopleService, type SchoolClass } from '@/lib/api/people';
import { ErrorState, LoadingState, Pagination } from '@/features/payments/ui';

function today(): string {
  return new Date().toISOString().slice(0, 10);
}

function statusVariant(status: string): 'success' | 'warning' | 'error' | 'neutral' {
  if (status === 'present') return 'success';
  if (status === 'late') return 'warning';
  if (status === 'absent') return 'error';
  return 'neutral';
}

export default function AdminAttendancePage() {
  const [classes, setClasses] = useState<SchoolClass[]>([]);
  const [classId, setClassId] = useState('');
  const [date, setDate] = useState(today());
  const [roster, setRoster] = useState<RosterEntry[] | null>(null);
  const [marks, setMarks] = useState<Record<number, AttendanceStatus>>({});
  const [rosterError, setRosterError] = useState('');
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState('');
  const [saveError, setSaveError] = useState('');

  const [records, setRecords] = useState<AttendanceRecord[] | null>(null);
  const [recordsError, setRecordsError] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  useEffect(() => {
    peopleService
      .listClasses()
      .then(setClasses)
      .catch((err) =>
        setRosterError(parseApiError(err, 'Could not load classes.').message)
      );
  }, []);

  const loadRoster = useCallback(async () => {
    if (!classId || !date) {
      setRoster(null);
      return;
    }
    setRosterError('');
    try {
      const data = await attendanceService.roster(Number(classId), date);
      setRoster(data.students);
      const initial: Record<number, AttendanceStatus> = {};
      for (const entry of data.students) {
        initial[entry.student_id] = entry.status ?? 'present';
      }
      setMarks(initial);
    } catch (err) {
      setRosterError(parseApiError(err, 'Could not load the class register.').message);
      setRoster([]);
    }
  }, [classId, date]);

  useEffect(() => {
    const run = async () => { await loadRoster(); };
    void run();
  }, [loadRoster]);

  const loadRecords = useCallback(async () => {
    setRecordsError('');
    try {
      const list = await attendanceService.listAdmin({
        class_id: classId ? Number(classId) : undefined,
        date: date || undefined,
        page,
        per_page: 50,
      });
      setRecords(list.items);
      setLastPage(list.lastPage);
      setTotal(list.total);
    } catch (err) {
      setRecordsError(parseApiError(err, 'Could not load attendance records.').message);
      setRecords([]);
    }
  }, [classId, date, page]);

  useEffect(() => {
    const run = async () => { await loadRecords(); };
    void run();
  }, [loadRecords]);

  async function handleSave() {
    if (!classId || !roster || roster.length === 0) return;
    setSaving(true);
    setSaveError('');
    setNotice('');
    try {
      const saved = await attendanceService.mark(
        Number(classId),
        date,
        roster.map((entry) => ({
          student_id: entry.student_id,
          status: marks[entry.student_id] ?? 'present',
        }))
      );
      setNotice(`Attendance saved for ${saved.length} student(s) on ${date}.`);
      await Promise.all([loadRoster(), loadRecords()]);
    } catch (err) {
      setSaveError(parseApiError(err, 'Could not save attendance.').message);
    } finally {
      setSaving(false);
    }
  }

  function markAll(status: AttendanceStatus) {
    if (!roster) return;
    const next: Record<number, AttendanceStatus> = {};
    for (const entry of roster) next[entry.student_id] = status;
    setMarks(next);
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Attendance"
          subtitle="Mark the daily register by class. Saving again for the same date corrects the register."
        />
        {notice && <Alert variant="success">{notice}</Alert>}
        {saveError && <Alert variant="error">{saveError}</Alert>}

        <Card>
          <CardHeader>
            <CardTitle>Mark register</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="grid gap-4 md:grid-cols-3">
              <Select
                label="Class"
                name="attendance_class"
                value={classId}
                placeholder="Select a class"
                options={classes.map((c) => ({
                  value: String(c.id),
                  label: c.section ? `${c.name} ${c.section}` : c.name,
                }))}
                onChange={(e) => {
                  setClassId(e.target.value);
                  setPage(1);
                }}
              />
              <Input
                label="Date"
                name="attendance_date"
                type="date"
                max={today()}
                value={date}
                onChange={(e) => {
                  setDate(e.target.value);
                  setPage(1);
                }}
              />
              <div className="flex items-end gap-2">
                <Button variant="outline" onClick={() => markAll('present')} disabled={!roster?.length}>
                  All present
                </Button>
                <Button variant="outline" onClick={() => markAll('absent')} disabled={!roster?.length}>
                  All absent
                </Button>
              </div>
            </div>

            {!classId ? (
              <EmptyState
                title="Select a class"
                description="Choose a class and date to load its register."
              />
            ) : roster === null ? (
              <LoadingState label="Loading register…" />
            ) : rosterError ? (
              <ErrorState message={rosterError} onRetry={() => void loadRoster()} />
            ) : roster.length === 0 ? (
              <EmptyState
                title="No active students in this class"
                description="Add students to the class before marking attendance."
              />
            ) : (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Student</th>
                        <th>Admission no.</th>
                        <th>Recorded</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {roster.map((entry) => (
                        <tr key={entry.student_id}>
                          <td>{entry.name}</td>
                          <td>{entry.admission_number}</td>
                          <td>
                            {entry.status ? (
                              <Badge variant={statusVariant(entry.status)}>{entry.status}</Badge>
                            ) : (
                              'Not marked'
                            )}
                          </td>
                          <td>
                            <div className="flex flex-wrap gap-1">
                              {ATTENDANCE_STATUSES.map((status) => (
                                <Button
                                  key={status}
                                  size="sm"
                                  variant={
                                    marks[entry.student_id] === status ? 'primary' : 'outline'
                                  }
                                  onClick={() =>
                                    setMarks({ ...marks, [entry.student_id]: status })
                                  }
                                >
                                  {status}
                                </Button>
                              ))}
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <Button onClick={() => void handleSave()} isLoading={saving}>
                  Save register for {date}
                </Button>
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Records{classId ? ' for selected class' : ''} on {date}</CardTitle>
          </CardHeader>
          <CardContent>
            {records === null ? (
              <LoadingState label="Loading records…" />
            ) : recordsError ? (
              <ErrorState message={recordsError} onRetry={() => void loadRecords()} />
            ) : records.length === 0 ? (
              <EmptyState
                title="No attendance records"
                description="Nothing has been marked for this selection yet."
              />
            ) : (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Student</th>
                        <th>Date</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {records.map((record) => (
                        <tr key={record.id}>
                          <td>{record.student?.name ?? `Student #${record.student_id}`}</td>
                          <td>{record.date}</td>
                          <td>
                            <Badge variant={statusVariant(record.status)}>{record.status}</Badge>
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
                  onPageChange={setPage}
                />
              </>
            )}
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
