'use client';

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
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
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  communicationsService,
  formatDateTime,
  toDateTimeLocal,
  type CalendarTerm,
  type SchoolEvent,
} from '@/lib/api/communications';
import { ErrorState, LoadingState } from '@/features/payments/ui';

interface FormState {
  title: string;
  description: string;
  event_date: string;
  end_date: string;
  location: string;
  is_public: boolean;
}

const emptyForm: FormState = {
  title: '',
  description: '',
  event_date: '',
  end_date: '',
  location: '',
  is_public: true,
};

function pad(n: number): string {
  return String(n).padStart(2, '0');
}

function dateKey(date: Date): string {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export default function AdminCalendarPage() {
  const now = useMemo(() => new Date(), []);
  const [cursor, setCursor] = useState(
    () => new Date(now.getFullYear(), now.getMonth(), 1)
  );
  const [events, setEvents] = useState<SchoolEvent[] | null>(null);
  const [terms, setTerms] = useState<CalendarTerm[]>([]);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [actionError, setActionError] = useState('');
  const [form, setForm] = useState<FormState>(emptyForm);
  const [editing, setEditing] = useState<SchoolEvent | null>(null);
  const [saving, setSaving] = useState(false);
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);

  // Visible grid: whole weeks covering the cursor month.
  const gridStart = useMemo(() => {
    const first = new Date(cursor.getFullYear(), cursor.getMonth(), 1);
    const start = new Date(first);
    start.setDate(first.getDate() - first.getDay());
    return start;
  }, [cursor]);
  const gridDays = useMemo(
    () =>
      Array.from({ length: 42 }, (_, i) => {
        const day = new Date(gridStart);
        day.setDate(gridStart.getDate() + i);
        return day;
      }),
    [gridStart]
  );

  const load = useCallback(async () => {
    setError('');
    try {
      const from = dateKey(gridDays[0]);
      const to = dateKey(gridDays[gridDays.length - 1]);
      const calendar = await communicationsService.getAdminCalendar({
        from,
        to,
      });
      setEvents(calendar.events);
      setTerms(calendar.terms);
    } catch (err) {
      setError(parseApiError(err, 'Could not load the calendar.').message);
      setEvents([]);
    }
  }, [gridDays]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  function moveMonth(delta: number) {
    setCursor(
      (current) => new Date(current.getFullYear(), current.getMonth() + delta, 1)
    );
  }

  function eventsOn(day: Date): SchoolEvent[] {
    const key = dateKey(day);
    return (events ?? []).filter((event) => {
      const start = dateKey(new Date(event.event_date));
      const end = event.end_date ? dateKey(new Date(event.end_date)) : start;
      return key >= start && key <= end;
    });
  }

  function termsOn(day: Date): CalendarTerm[] {
    const key = dateKey(day);
    return terms.filter((term) => key >= term.start_date && key <= term.end_date);
  }

  function startEdit(event: SchoolEvent) {
    setEditing(event);
    setForm({
      title: event.title,
      description: event.description ?? '',
      event_date: toDateTimeLocal(event.event_date),
      end_date: toDateTimeLocal(event.end_date),
      location: event.location ?? '',
      is_public: event.is_public,
    });
    setActionError('');
  }

  function resetForm() {
    setEditing(null);
    setForm(emptyForm);
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setActionError('');
    setNotice('');
    const input = {
      title: form.title.trim(),
      description: form.description.trim() || null,
      event_date: form.event_date
        ? new Date(form.event_date).toISOString()
        : '',
      end_date: form.end_date ? new Date(form.end_date).toISOString() : null,
      location: form.location.trim() || null,
      is_public: form.is_public,
    };
    try {
      if (editing) {
        await communicationsService.updateEvent(editing.id, input);
        setNotice('Event updated.');
      } else {
        await communicationsService.createEvent(input);
        setNotice('Event created.');
      }
      resetForm();
      await load();
    } catch (err) {
      setActionError(parseApiError(err, 'Could not save the event.').message);
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    setActionError('');
    try {
      await communicationsService.deleteEvent(id);
      setConfirmDeleteId(null);
      if (editing?.id === id) resetForm();
      setNotice('Event deleted.');
      await load();
    } catch (err) {
      setActionError(parseApiError(err, 'Could not delete the event.').message);
    }
  }

  const monthLabel = cursor.toLocaleString(undefined, {
    month: 'long',
    year: 'numeric',
  });
  const monthEvents = (events ?? []).filter((event) => {
    const start = new Date(event.event_date);
    return (
      start.getFullYear() === cursor.getFullYear() &&
      start.getMonth() === cursor.getMonth()
    );
  });

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Calendar"
          subtitle="All school events (public and internal) with term dates. Public events also appear on the website and parent calendar."
        />
        {notice && <Alert variant="success">{notice}</Alert>}
        {actionError && <Alert variant="error">{actionError}</Alert>}

        <Card>
          <CardHeader>
            <div className="flex flex-wrap items-center justify-between gap-3">
              <CardTitle>{monthLabel}</CardTitle>
              <div className="flex gap-2">
                <Button variant="outline" size="sm" onClick={() => moveMonth(-1)}>
                  Previous month
                </Button>
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() =>
                    setCursor(new Date(now.getFullYear(), now.getMonth(), 1))
                  }
                >
                  Today
                </Button>
                <Button variant="outline" size="sm" onClick={() => moveMonth(1)}>
                  Next month
                </Button>
              </div>
            </div>
          </CardHeader>
          <CardContent>
            {events === null ? (
              <LoadingState label="Loading calendar…" />
            ) : error ? (
              <ErrorState message={error} onRetry={() => void load()} />
            ) : (
              <div className="overflow-x-auto">
                <div className="grid min-w-[720px] grid-cols-7 gap-px bg-neutral-200 text-sm">
                  {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(
                    (day) => (
                      <div
                        key={day}
                        className="bg-neutral-50 px-2 py-1 font-medium text-neutral-600"
                      >
                        {day}
                      </div>
                    )
                  )}
                  {gridDays.map((day) => {
                    const inMonth = day.getMonth() === cursor.getMonth();
                    const isToday = dateKey(day) === dateKey(now);
                    const dayEvents = eventsOn(day);
                    const dayTerms = termsOn(day);
                    return (
                      <div
                        key={dateKey(day)}
                        className={`min-h-24 bg-white p-1.5 ${
                          inMonth ? '' : 'opacity-50'
                        }`}
                      >
                        <div
                          className={`mb-1 text-xs font-semibold ${
                            isToday ? 'text-primary-700' : 'text-neutral-700'
                          }`}
                        >
                          {day.getDate()}
                          {isToday ? ' · today' : ''}
                        </div>
                        {dayTerms.map((term) => (
                          <div
                            key={`term-${term.id}`}
                            className="mb-1 rounded bg-amber-50 px-1 py-0.5 text-[11px] text-amber-800"
                            title={`${term.name}${term.academic_session_name ? ` (${term.academic_session_name})` : ''}: ${term.start_date} to ${term.end_date}`}
                          >
                            {term.name}
                            {term.is_current ? ' (current)' : ''}
                          </div>
                        ))}
                        {dayEvents.slice(0, 3).map((event) => (
                          <button
                            key={event.id}
                            type="button"
                            onClick={() => startEdit(event)}
                            className={`mb-1 block w-full truncate rounded px-1 py-0.5 text-left text-[11px] ${
                              event.is_public
                                ? 'bg-primary-50 text-primary-800'
                                : 'bg-neutral-100 text-neutral-700'
                            }`}
                            title={`${event.title} — ${formatDateTime(event.event_date)}${event.is_public ? '' : ' (internal)'}`}
                          >
                            {event.title}
                            {event.is_public ? '' : ' (internal)'}
                          </button>
                        ))}
                        {dayEvents.length > 3 && (
                          <div className="text-[11px] text-neutral-500">
                            +{dayEvents.length - 3} more
                          </div>
                        )}
                      </div>
                    );
                  })}
                </div>
              </div>
            )}
          </CardContent>
        </Card>

        <div className="grid gap-6 lg:grid-cols-2">
          <Card>
            <CardHeader>
              <CardTitle>Events in {monthLabel}</CardTitle>
            </CardHeader>
            <CardContent>
              {events !== null && monthEvents.length === 0 ? (
                <EmptyState
                  title="No events this month"
                  description="Create one with the form, or move to another month."
                />
              ) : (
                <ul className="space-y-3">
                  {monthEvents.map((event) => (
                    <li
                      key={event.id}
                      className="flex flex-wrap items-start justify-between gap-3 border-b border-neutral-100 pb-3 last:border-0"
                    >
                      <div>
                        <div className="font-medium text-neutral-900">
                          {event.title}{' '}
                          {event.is_public ? (
                            <Badge variant="primary">Public</Badge>
                          ) : (
                            <Badge variant="neutral">Internal</Badge>
                          )}
                        </div>
                        <div className="text-sm text-neutral-500">
                          {formatDateTime(event.event_date)}
                          {event.end_date
                            ? ` → ${formatDateTime(event.end_date)}`
                            : ''}
                          {event.location ? ` · ${event.location}` : ''}
                        </div>
                      </div>
                      <div className="flex gap-2">
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => startEdit(event)}
                        >
                          Edit
                        </Button>
                        {confirmDeleteId === event.id ? (
                          <>
                            <Button
                              variant="danger"
                              size="sm"
                              onClick={() => void handleDelete(event.id)}
                            >
                              Confirm delete
                            </Button>
                            <Button
                              variant="ghost"
                              size="sm"
                              onClick={() => setConfirmDeleteId(null)}
                            >
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setConfirmDeleteId(event.id)}
                          >
                            Delete
                          </Button>
                        )}
                      </div>
                    </li>
                  ))}
                </ul>
              )}
              {terms.length > 0 && (
                <div className="mt-4 border-t border-neutral-100 pt-3 text-sm text-neutral-600">
                  <span className="font-medium text-neutral-900">
                    Term dates in view:{' '}
                  </span>
                  {terms
                    .map(
                      (term) =>
                        `${term.name} (${term.start_date} → ${term.end_date})`
                    )
                    .join(' · ')}
                </div>
              )}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{editing ? 'Edit event' : 'New event'}</CardTitle>
            </CardHeader>
            <CardContent>
              <form onSubmit={handleSubmit} className="space-y-4">
                <Input
                  label="Title"
                  name="calendar_event_title"
                  required
                  value={form.title}
                  onChange={(e) => setForm({ ...form, title: e.target.value })}
                />
                <Textarea
                  label="Description"
                  name="calendar_event_description"
                  value={form.description}
                  onChange={(e) =>
                    setForm({ ...form, description: e.target.value })
                  }
                />
                <div className="grid gap-4 md:grid-cols-2">
                  <Input
                    label="Starts"
                    name="calendar_event_date"
                    type="datetime-local"
                    required
                    value={form.event_date}
                    onChange={(e) =>
                      setForm({ ...form, event_date: e.target.value })
                    }
                  />
                  <Input
                    label="Ends (optional)"
                    name="calendar_event_end"
                    type="datetime-local"
                    value={form.end_date}
                    onChange={(e) =>
                      setForm({ ...form, end_date: e.target.value })
                    }
                  />
                </div>
                <Input
                  label="Location"
                  name="calendar_event_location"
                  value={form.location}
                  onChange={(e) =>
                    setForm({ ...form, location: e.target.value })
                  }
                />
                <label className="flex items-center gap-2 text-sm">
                  <input
                    type="checkbox"
                    checked={form.is_public}
                    onChange={(e) =>
                      setForm({ ...form, is_public: e.target.checked })
                    }
                  />
                  Public (website + parent calendar). Uncheck for internal
                  staff-only events.
                </label>
                <div className="flex gap-2">
                  <Button type="submit" isLoading={saving} disabled={saving}>
                    {editing ? 'Save event' : 'Create event'}
                  </Button>
                  {editing && (
                    <Button type="button" variant="outline" onClick={resetForm}>
                      Cancel
                    </Button>
                  )}
                </div>
              </form>
            </CardContent>
          </Card>
        </div>
      </div>
    </AdminLayout>
  );
}
