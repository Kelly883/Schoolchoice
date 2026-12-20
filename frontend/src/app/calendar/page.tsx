import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { EmptyState } from '@/components/ui/EmptyState';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import {
  formatPublicDate,
  formatPublicDateTime,
  getPublicCalendar,
  pageMetadata,
  type PublicEvent,
} from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'School Calendar',
  description:
    'The school calendar — published events, open days and term dates for the academic year.',
  path: '/calendar',
});

interface MonthGroup {
  key: string;
  label: string;
  events: PublicEvent[];
}

/** Group dated events by calendar month, earliest first. Undated or
 * invalid-dated entries are dropped rather than shown with a made-up
 * date. */
function groupByMonth(events: PublicEvent[]): MonthGroup[] {
  const dated = events
    .map((event) => ({ event, time: Date.parse(event.event_date) }))
    .filter(({ time }) => !Number.isNaN(time))
    .sort((a, b) => a.time - b.time);

  const groups = new Map<string, MonthGroup>();
  for (const { event, time } of dated) {
    const date = new Date(time);
    const key = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
    const label = date.toLocaleDateString('en-GB', {
      month: 'long',
      year: 'numeric',
    });
    const group = groups.get(key) ?? { key, label, events: [] };
    group.events.push(event);
    groups.set(key, group);
  }
  return [...groups.values()];
}

export default async function CalendarPage() {
  const calendar = await getPublicCalendar();
  const monthGroups = calendar.ok ? groupByMonth(calendar.data.events) : [];
  const termDates = calendar.ok ? calendar.data.termDates : [];
  const hasContent = monthGroups.length > 0 || termDates.length > 0;

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'School Calendar', path: '/calendar' },
          ]}
        />
        <PageHeader
          title="School Calendar"
          subtitle="Published events and term dates for the academic year."
        />

        {!calendar.ok ? (
          <Alert variant="warning" title="Calendar is temporarily unavailable">
            We could not load the school calendar just now. Please check back
            shortly, or{' '}
            <Link href="/contact" className="underline">
              contact the school office
            </Link>{' '}
            for key dates.
          </Alert>
        ) : !hasContent ? (
          <EmptyState
            headingLevel={2}
            title="No calendar dates published yet"
            description="There are no public events or term dates on the calendar right now. New dates are announced here and in our school news."
            action={
              <Link href="/news" className="btn-primary btn-sm">
                Read School News
              </Link>
            }
          />
        ) : (
          <div className="space-y-12">
            {termDates.length > 0 && (
              <section aria-labelledby="term-dates-heading">
                <h2
                  id="term-dates-heading"
                  className="mb-4 text-2xl font-semibold text-neutral-900"
                >
                  Term Dates
                </h2>
                <ul className="divide-y divide-neutral-100 rounded-xl border border-neutral-200 bg-surface">
                  {termDates.map((term) => (
                    <li
                      key={term.id}
                      className="flex flex-wrap items-center justify-between gap-2 px-5 py-4"
                    >
                      <span className="flex items-center gap-3">
                        <span className="font-medium text-neutral-900">
                          {term.name}
                        </span>
                        <Badge variant={term.kind === 'session' ? 'primary' : 'secondary'}>
                          {term.kind === 'session' ? 'Session' : 'Term'}
                        </Badge>
                      </span>
                      <span className="text-sm text-neutral-500">
                        <time dateTime={term.start_date}>
                          {formatPublicDate(term.start_date)}
                        </time>
                        {term.end_date && (
                          <>
                            {' – '}
                            <time dateTime={term.end_date}>
                              {formatPublicDate(term.end_date)}
                            </time>
                          </>
                        )}
                      </span>
                    </li>
                  ))}
                </ul>
              </section>
            )}

            {monthGroups.map((group) => (
              <section key={group.key} aria-labelledby={`calendar-${group.key}`}>
                <h2
                  id={`calendar-${group.key}`}
                  className="mb-4 text-2xl font-semibold text-neutral-900"
                >
                  {group.label}
                </h2>
                <ul className="space-y-4">
                  {group.events.map((event) => (
                    <li key={event.id} className="card card-padded">
                      <h3 className="mb-1 text-lg font-semibold text-neutral-900">
                        {event.title}
                      </h3>
                      <p className="mb-2 text-sm text-neutral-500">
                        <time dateTime={event.event_date}>
                          {formatPublicDateTime(event.event_date)}
                        </time>
                        {event.end_date && (
                          <>
                            {' – '}
                            <time dateTime={event.end_date}>
                              {formatPublicDateTime(event.end_date)}
                            </time>
                          </>
                        )}
                        {event.location ? ` · ${event.location}` : ''}
                      </p>
                      {event.description && (
                        <p className="text-neutral-600">{event.description}</p>
                      )}
                    </li>
                  ))}
                </ul>
              </section>
            ))}

            <p className="text-sm text-neutral-500">
              Looking for event details? See{' '}
              <Link href="/events" className="font-medium text-primary-600 hover:underline">
                upcoming events
              </Link>
              .
            </p>
          </div>
        )}
      </div>
    </PublicLayout>
  );
}
