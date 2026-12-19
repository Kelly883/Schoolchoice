'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { TeacherLayout } from '@/components/layout';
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
import { parseApiError } from '@/lib/api/errors';
import {
  DAY_NAMES,
  teacherService,
  type TeacherDashboard,
} from '@/lib/api/teacher';

export default function TeacherDashboardPage() {
  const [data, setData] = useState<TeacherDashboard | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      setData(await teacherService.dashboard());
      setLoadError('');
    } catch (err) {
      setData(null);
      setLoadError(parseApiError(err, 'Could not load your dashboard.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <TeacherLayout>
      <div className="space-y-6">
        <PageHeader
          title={data?.profile.name ? `Welcome, ${data.profile.name}` : 'Teacher Dashboard'}
          subtitle="Your classes, today's lessons and register status."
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
                  <CardTitle>
                    Today&apos;s lessons ({DAY_NAMES[data.today.day_of_week - 1]})
                  </CardTitle>
                </CardHeader>
                <CardContent>
                  {data.today.lessons.length === 0 ? (
                    <EmptyState
                      title="No lessons today"
                      description="You have no timetabled lessons today."
                    />
                  ) : (
                    <ul className="space-y-3">
                      {data.today.lessons.map((lesson) => (
                        <li
                          key={lesson.id}
                          className="flex flex-wrap items-center justify-between gap-2 border-b border-neutral-100 pb-3 last:border-0 last:pb-0"
                        >
                          <div>
                            <p className="font-medium text-neutral-900">
                              {lesson.subject_name ?? 'Lesson'}
                              {lesson.class_name ? ` · ${lesson.class_name}` : ''}
                            </p>
                            <p className="text-sm text-neutral-500">
                              {lesson.start_time}–{lesson.end_time}
                              {lesson.room ? ` · Room ${lesson.room}` : ''}
                            </p>
                          </div>
                          <Link
                            href="/teacher/timetable"
                            className="text-sm text-primary-600 hover:text-primary-700"
                          >
                            Timetable
                          </Link>
                        </li>
                      ))}
                    </ul>
                  )}
                </CardContent>
              </Card>

              <Card>
                <CardHeader>
                  <CardTitle>Today&apos;s register</CardTitle>
                </CardHeader>
                <CardContent>
                  {data.today.attendance.length === 0 ? (
                    <EmptyState
                      title="No form class"
                      description="Register status shows here for classes where you are the form teacher."
                    />
                  ) : (
                    <ul className="space-y-3">
                      {data.today.attendance.map((row) => (
                        <li
                          key={row.class_id}
                          className="flex flex-wrap items-center justify-between gap-2 border-b border-neutral-100 pb-3 last:border-0 last:pb-0"
                        >
                          <div>
                            <p className="font-medium text-neutral-900">{row.class_name}</p>
                            <p className="text-sm text-neutral-500">
                              {row.marked_count} of {row.students_count} marked
                            </p>
                          </div>
                          <div className="flex items-center gap-3">
                            <Badge variant={row.complete ? 'success' : 'warning'}>
                              {row.complete ? 'Complete' : 'Not complete'}
                            </Badge>
                            <Link
                              href={`/teacher/attendance?class_id=${row.class_id}`}
                              className="text-sm text-primary-600 hover:text-primary-700"
                            >
                              Mark
                            </Link>
                          </div>
                        </li>
                      ))}
                    </ul>
                  )}
                </CardContent>
              </Card>
            </div>

            <Card>
              <CardHeader>
                <CardTitle>My classes</CardTitle>
              </CardHeader>
              <CardContent>
                {data.classes.length === 0 ? (
                  <EmptyState
                    title="No classes assigned"
                    description="Classes where you are form teacher or teach a subject will appear here. Contact the school office if this looks wrong."
                  />
                ) : (
                  <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {data.classes.map((cls) => (
                      <Link
                        key={cls.id}
                        href={`/teacher/classes/${cls.id}`}
                        className="rounded-lg border border-neutral-200 p-4 hover:border-primary-300 hover:bg-primary-50/40 transition-colors"
                      >
                        <div className="flex items-center justify-between gap-2">
                          <p className="font-semibold text-neutral-900">{cls.name}</p>
                          {cls.is_form_class && <Badge variant="primary">Form class</Badge>}
                        </div>
                        <p className="mt-1 text-sm text-neutral-500">
                          {cls.students_count} student{cls.students_count === 1 ? '' : 's'}
                        </p>
                        {cls.subjects.length > 0 && (
                          <p className="mt-2 text-sm text-neutral-600">
                            You teach: {cls.subjects.map((s) => s.name).join(', ')}
                          </p>
                        )}
                      </Link>
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>
          </>
        ) : null}
      </div>
    </TeacherLayout>
  );
}
