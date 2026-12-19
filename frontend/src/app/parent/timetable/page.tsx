'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, Spinner } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { DAY_NAMES, timetableService, type ParentTimetable } from '@/lib/api/timetable';

export default function ParentTimetablePage() {
  const [data, setData] = useState<ParentTimetable | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      setData(await timetableService.parentList());
    } catch (err) {
      setError(parseApiError(err, 'Could not load the timetable.').message);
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

  const classGroups = useMemo(() => {
    if (!data) return [];
    const byClass = new Map<number, { className: string; children: string[] }>();
    for (const child of data.children) {
      if (child.class_id === null) continue;
      const group = byClass.get(child.class_id) ?? {
        className: child.class_name ?? 'Class',
        children: [],
      };
      group.children.push(`${child.first_name} ${child.last_name}`);
      byClass.set(child.class_id, group);
    }
    return [...byClass.entries()].map(([classId, group]) => ({
      classId,
      ...group,
      entries: data.entries.filter((entry) => entry.class_id === classId),
    }));
  }, [data]);

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader title="Timetable" subtitle="Your children's weekly class schedules." />

        {loading && (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading timetable…
          </div>
        )}

        {!loading && error && (
          <Alert variant="error" title="Timetable unavailable">
            <p>{error}</p>
            <Button variant="outline" size="sm" className="mt-3" onClick={load}>
              Try again
            </Button>
          </Alert>
        )}

        {!loading && !error && data && classGroups.length === 0 && (
          <Card>
            <CardContent className="pt-6">
              <EmptyState
                title="No timetable available"
                description={
                  data.children.length === 0
                    ? 'Once the school links your children to your account, their timetable will appear here.'
                    : 'Your children have not been assigned to a class yet.'
                }
              />
            </CardContent>
          </Card>
        )}

        {!loading &&
          !error &&
          classGroups.map((group) => (
            <Card key={group.classId}>
              <CardHeader>
                <CardTitle>
                  {group.className} — {group.children.join(', ')}
                </CardTitle>
              </CardHeader>
              <CardContent>
                {group.entries.length === 0 ? (
                  <EmptyState
                    title="No lessons scheduled"
                    description="The school has not published a timetable for this class yet."
                  />
                ) : (
                  <div className="space-y-5">
                    {DAY_NAMES.map((dayName, index) => {
                      const dayEntries = group.entries.filter((entry) => entry.day_of_week === index + 1);
                      if (dayEntries.length === 0) return null;
                      return (
                        <div key={dayName}>
                          <h3 className="text-sm font-semibold text-neutral-900 mb-2">{dayName}</h3>
                          <ul className="divide-y divide-neutral-100">
                            {dayEntries.map((entry) => (
                              <li key={entry.id} className="py-2 flex items-center justify-between gap-4">
                                <div>
                                  <span className="font-medium text-neutral-900">{entry.subject_name ?? 'Subject'}</span>
                                  {entry.teacher_name && (
                                    <span className="text-sm text-neutral-500"> · {entry.teacher_name}</span>
                                  )}
                                  {entry.room && <span className="text-sm text-neutral-500"> · {entry.room}</span>}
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
                )}
              </CardContent>
            </Card>
          ))}
      </div>
    </ParentLayout>
  );
}
