'use client';

import { useCallback, useEffect, useState } from 'react';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Card,
  CardContent,
  EmptyState,
  Spinner,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { DAY_NAMES } from '@/lib/api/timetable';
import {
  studentService,
  type StudentTimetableEntry,
} from '@/lib/api/student';

export default function StudentTimetablePage() {
  const [entries, setEntries] = useState<StudentTimetableEntry[] | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      setEntries(await studentService.timetable());
      setLoadError('');
    } catch (err) {
      setEntries(null);
      setLoadError(
        parseApiError(err, 'Could not load your timetable.').message
      );
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Timetable"
        subtitle="Your weekly class schedule."
      />
      {loadError && (
        <Alert variant="error">
          {loadError}{' '}
          <button type="button" className="underline" onClick={() => void load()}>
            Retry
          </button>
        </Alert>
      )}

      {entries === null && !loadError ? (
        <div className="flex items-center gap-3 py-6">
          <Spinner /> <span>Loading timetable…</span>
        </div>
      ) : entries !== null && entries.length === 0 ? (
        <Card>
          <CardContent>
            <EmptyState
              title="No timetable yet"
              description="The school has not published a timetable for your class yet."
            />
          </CardContent>
        </Card>
      ) : (
        <Card>
          <CardContent>
            <div className="space-y-5">
              {DAY_NAMES.map((dayName, index) => {
                const dayEntries = (entries ?? [])
                  .filter((entry) => entry.day_of_week === index + 1)
                  .sort((a, b) => a.start_time.localeCompare(b.start_time));
                if (dayEntries.length === 0) return null;
                return (
                  <div key={dayName}>
                    <h2 className="text-sm font-semibold text-neutral-900 mb-2">
                      {dayName}
                    </h2>
                    <ul className="divide-y divide-neutral-100">
                      {dayEntries.map((entry) => (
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
                  </div>
                );
              })}
            </div>
          </CardContent>
        </Card>
      )}
    </div>
  );
}
