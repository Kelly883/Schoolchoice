'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Spinner,
} from '@/components/ui';
import { formatDateTime } from '@/lib/api/communications';
import { parseApiError } from '@/lib/api/errors';
import { formatScore } from '@/lib/api/assignments';
import { studentService, type StudentDashboard } from '@/lib/api/student';
import {
  DueLabel,
  SubmissionStateBadge,
  assignmentMeta,
} from '@/features/assignments/ui';

export default function StudentDashboardPage() {
  const [data, setData] = useState<StudentDashboard | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      setData(await studentService.dashboard());
      setLoadError('');
    } catch (err) {
      setData(null);
      setLoadError(
        parseApiError(err, 'Could not load your dashboard.').message
      );
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  const subtitle = data
    ? [
        data.student.class_name,
        data.student.admission_number
          ? `Admission ${data.student.admission_number}`
          : null,
      ]
        .filter(Boolean)
        .join(' · ') || 'Your timetable, attendance, results and assignments.'
    : 'Your timetable, attendance, results and assignments.';

  return (
    <div className="space-y-6">
      <PageHeader
        title={
          data?.student.name ? `Welcome, ${data.student.name}` : 'Student Dashboard'
        }
        subtitle={subtitle}
      />
      {loadError && (
        <Alert variant="error">
          {loadError}{' '}
          <button type="button" className="underline" onClick={() => void load()}>
            Retry
          </button>
        </Alert>
      )}

      {data === null && !loadError ? (
        <div className="flex items-center gap-3 py-6">
          <Spinner /> <span>Loading your dashboard…</span>
        </div>
      ) : data !== null ? (
        <>
          <div className="grid gap-6 lg:grid-cols-2">
            <Card>
              <CardHeader>
                <CardTitle>Today&apos;s timetable</CardTitle>
              </CardHeader>
              <CardContent>
                {data.today_timetable.length === 0 ? (
                  <EmptyState
                    title="No lessons today"
                    description="You have no timetabled lessons today."
                  />
                ) : (
                  <ul className="divide-y divide-neutral-100">
                    {data.today_timetable.map((entry) => (
                      <li
                        key={entry.id}
                        className="py-2 flex items-center justify-between gap-4"
                      >
                        <div>
                          <span className="font-medium text-neutral-900">
                            {entry.subject_name ?? 'Subject'}
                          </span>
                          {entry.teacher_name && (
                            <span className="text-sm text-neutral-500">
                              {' '}
                              · {entry.teacher_name}
                            </span>
                          )}
                          {entry.room && (
                            <span className="text-sm text-neutral-500">
                              {' '}
                              · {entry.room}
                            </span>
                          )}
                        </div>
                        <span className="text-sm text-neutral-600 whitespace-nowrap">
                          {entry.start_time} – {entry.end_time}
                        </span>
                      </li>
                    ))}
                  </ul>
                )}
                <Link
                  href="/student/timetable"
                  className="mt-3 inline-block text-sm font-medium text-primary-600 hover:underline"
                >
                  Full timetable
                </Link>
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Attendance</CardTitle>
              </CardHeader>
              <CardContent>
                {data.attendance.total === 0 ? (
                  <EmptyState
                    title="No attendance marked yet"
                    description="Your attendance will appear here once the register is marked."
                  />
                ) : (
                  <p className="text-sm">
                    <strong>
                      {data.attendance.percentage !== null
                        ? `${data.attendance.percentage}%`
                        : '—'}
                    </strong>{' '}
                    attendance over {data.attendance.total} marked day(s) —
                    present {data.attendance.present}, late{' '}
                    {data.attendance.late}, absent {data.attendance.absent}
                    {data.attendance.excused
                      ? `, excused ${data.attendance.excused}`
                      : ''}
                    .
                  </p>
                )}
                <Link
                  href="/student/attendance"
                  className="mt-3 inline-block text-sm font-medium text-primary-600 hover:underline"
                >
                  Attendance record
                </Link>
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Assignments due</CardTitle>
              </CardHeader>
              <CardContent>
                {data.assignments_due.length === 0 ? (
                  <EmptyState
                    title="Nothing due"
                    description="You have no assignments due right now."
                  />
                ) : (
                  <ul className="divide-y divide-neutral-100">
                    {data.assignments_due.map((assignment) => (
                      <li key={assignment.id} className="py-3">
                        <div className="flex flex-wrap items-center gap-2">
                          <Link
                            href={`/student/assignments/${assignment.id}`}
                            className="font-medium text-primary-700 hover:underline"
                          >
                            {assignment.title}
                          </Link>
                          <SubmissionStateBadge
                            assignment={assignment}
                            submission={assignment.my_submission}
                          />
                        </div>
                        <p className="mt-1 text-sm text-neutral-500">
                          {assignmentMeta(assignment)}
                          {assignmentMeta(assignment) ? ' · ' : ''}
                          <DueLabel assignment={assignment} />
                        </p>
                      </li>
                    ))}
                  </ul>
                )}
                <Link
                  href="/student/assignments"
                  className="mt-3 inline-block text-sm font-medium text-primary-600 hover:underline"
                >
                  All assignments
                </Link>
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Recent results</CardTitle>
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
                      <li
                        key={result.id}
                        className="py-2 flex items-center justify-between gap-4"
                      >
                        <span className="font-medium text-neutral-900">
                          {result.subject_name ?? 'Subject'}
                          {result.term_name && (
                            <span className="text-sm font-normal text-neutral-500">
                              {' '}
                              · {result.term_name}
                            </span>
                          )}
                        </span>
                        <span className="flex items-center gap-2 text-sm text-neutral-600 whitespace-nowrap">
                          {formatScore(result.score)} /{' '}
                          {formatScore(result.max_score)}
                          {result.grade && (
                            <Badge variant="primary">{result.grade}</Badge>
                          )}
                        </span>
                      </li>
                    ))}
                  </ul>
                )}
                <Link
                  href="/student/results"
                  className="mt-3 inline-block text-sm font-medium text-primary-600 hover:underline"
                >
                  All results
                </Link>
              </CardContent>
            </Card>
          </div>

          <Card>
            <CardHeader>
              <CardTitle>Announcements</CardTitle>
            </CardHeader>
            <CardContent>
              {data.announcements.length === 0 ? (
                <EmptyState
                  title="No announcements"
                  description="School notices for you will appear here."
                />
              ) : (
                <ul className="divide-y divide-neutral-100">
                  {data.announcements.map((announcement) => (
                    <li key={announcement.id} className="py-3">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium text-neutral-900">
                          {announcement.title}
                        </span>
                        {announcement.is_pinned && (
                          <Badge variant="primary">Pinned</Badge>
                        )}
                      </div>
                      <p className="mt-1 whitespace-pre-wrap text-sm text-neutral-700">
                        {announcement.content}
                      </p>
                      {announcement.published_at && (
                        <p className="mt-1 text-xs text-neutral-500">
                          {formatDateTime(announcement.published_at)}
                        </p>
                      )}
                    </li>
                  ))}
                </ul>
              )}
              <Link
                href="/student/announcements"
                className="mt-3 inline-block text-sm font-medium text-primary-600 hover:underline"
              >
                All announcements
              </Link>
            </CardContent>
          </Card>
        </>
      ) : null}
    </div>
  );
}
