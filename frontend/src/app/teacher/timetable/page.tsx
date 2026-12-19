'use client';

import { useCallback, useEffect, useState } from 'react';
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
import { DAY_NAMES, teacherService, type TimetableEntry } from '@/lib/api/teacher';

export default function TeacherTimetablePage() {
  const [days, setDays] = useState<{ day_of_week: number; entries: TimetableEntry[] }[] | null>(
    null
  );
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      const data = await teacherService.timetable();
      setDays(data.days);
      setLoadError('');
    } catch (err) {
      setDays(null);
      setLoadError(parseApiError(err, 'Could not load your timetable.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  const todayDow = ((new Date().getDay() + 6) % 7) + 1; // ISO: Mon=1..Sun=7
  const hasAny = days?.some((d) => d.entries.length > 0) ?? false;

  return (
    <TeacherLayout>
      <div className="space-y-6">
        <PageHeader title="My Timetable" subtitle="Lessons assigned to you each week." />
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        {days === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading your timetable…</span>
          </div>
        ) : days !== null && !hasAny ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No lessons timetabled"
                description="Lessons assigned to you by the school office will appear here."
              />
            </CardContent>
          </Card>
        ) : days !== null ? (
          <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            {days
              .filter((day) => day.entries.length > 0 || day.day_of_week <= 5)
              .map((day) => (
                <Card key={day.day_of_week}>
                  <CardHeader>
                    <CardTitle>
                      <span className="flex items-center gap-2">
                        {DAY_NAMES[day.day_of_week - 1]}
                        {day.day_of_week === todayDow && <Badge variant="primary">Today</Badge>}
                      </span>
                    </CardTitle>
                  </CardHeader>
                  <CardContent>
                    {day.entries.length === 0 ? (
                      <p className="text-sm text-neutral-500">No lessons.</p>
                    ) : (
                      <ul className="space-y-3">
                        {day.entries.map((entry) => (
                          <li
                            key={entry.id}
                            className="border-b border-neutral-100 pb-3 last:border-0 last:pb-0"
                          >
                            <p className="font-medium text-neutral-900">
                              {entry.subject_name ?? 'Lesson'}
                              {entry.class_name ? ` · ${entry.class_name}` : ''}
                            </p>
                            <p className="text-sm text-neutral-500">
                              {entry.start_time}–{entry.end_time}
                              {entry.room ? ` · Room ${entry.room}` : ''}
                            </p>
                          </li>
                        ))}
                      </ul>
                    )}
                  </CardContent>
                </Card>
              ))}
          </div>
        ) : null}
      </div>
    </TeacherLayout>
  );
}
