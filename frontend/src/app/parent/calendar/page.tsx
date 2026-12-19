'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import { ParentLayout } from '@/components/layout';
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
  communicationsService,
  formatDateOnly,
  formatDateTime,
  type ParentCalendar,
} from '@/lib/api/communications';

export default function ParentCalendarPage() {
  const [calendar, setCalendar] = useState<ParentCalendar | null>(null);
  const [loadError, setLoadError] = useState('');
  const [now] = useState(() => Date.now());

  const load = useCallback(async () => {
    try {
      setCalendar(await communicationsService.getParentCalendar());
      setLoadError('');
    } catch (err) {
      setCalendar(null);
      setLoadError(parseApiError(err, 'Could not load the calendar.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  const upcoming = useMemo(() => {
    if (!calendar) return [];
    return calendar.events.filter(
      (e) => new Date(e.end_date ?? e.event_date).getTime() >= now
    );
  }, [calendar, now]);

  const recent = useMemo(() => {
    if (!calendar) return [];
    return calendar.events
      .filter((e) => new Date(e.end_date ?? e.event_date).getTime() < now)
      .slice()
      .reverse();
  }, [calendar, now]);

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Calendar"
          subtitle="School events and term dates."
        />
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        {calendar === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading calendar…</span>
          </div>
        ) : calendar !== null ? (
          <>
            <Card>
              <CardHeader>
                <CardTitle>Term dates</CardTitle>
              </CardHeader>
              <CardContent>
                {calendar.terms.length === 0 ? (
                  <EmptyState
                    title="No term dates yet"
                    description="Term dates will appear here once the school publishes them."
                  />
                ) : (
                  <ul className="divide-y">
                    {calendar.terms.map((t) => (
                      <li key={t.id} className="flex flex-wrap items-center gap-2 py-3">
                        <span className="font-medium">{t.name}</span>
                        {t.academic_session_name && (
                          <span className="text-sm text-neutral-500">
                            {t.academic_session_name}
                          </span>
                        )}
                        {t.is_current && <Badge variant="success">Current term</Badge>}
                        <span className="ml-auto text-sm text-neutral-600">
                          {formatDateOnly(t.start_date)} – {formatDateOnly(t.end_date)}
                        </span>
                      </li>
                    ))}
                  </ul>
                )}
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Upcoming events</CardTitle>
              </CardHeader>
              <CardContent>
                {upcoming.length === 0 ? (
                  <EmptyState
                    title="No upcoming events"
                    description="School events will appear here."
                  />
                ) : (
                  <ul className="divide-y">
                    {upcoming.map((e) => (
                      <li key={e.id} className="flex gap-4 py-4">
                        {e.image_url && (
                          // eslint-disable-next-line @next/next/no-img-element
                          <img
                            src={e.image_url}
                            alt={e.title}
                            className="h-16 w-24 shrink-0 rounded object-cover"
                          />
                        )}
                        <div>
                          <p className="font-medium">{e.title}</p>
                          <p className="mt-1 text-sm text-neutral-600">
                            {formatDateTime(e.event_date)}
                            {e.end_date ? ` – ${formatDateTime(e.end_date)}` : ''}
                            {e.location ? ` · ${e.location}` : ''}
                          </p>
                          {e.description && (
                            <p className="mt-1 whitespace-pre-wrap text-sm text-neutral-600">
                              {e.description}
                            </p>
                          )}
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </CardContent>
            </Card>

            {recent.length > 0 && (
              <Card>
                <CardHeader>
                  <CardTitle>Recent events</CardTitle>
                </CardHeader>
                <CardContent>
                  <ul className="divide-y">
                    {recent.map((e) => (
                      <li key={e.id} className="py-3">
                        <p className="font-medium">{e.title}</p>
                        <p className="mt-1 text-sm text-neutral-600">
                          {formatDateTime(e.event_date)}
                          {e.location ? ` · ${e.location}` : ''}
                        </p>
                      </li>
                    ))}
                  </ul>
                </CardContent>
              </Card>
            )}
          </>
        ) : null}
      </div>
    </ParentLayout>
  );
}
