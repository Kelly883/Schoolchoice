import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { CmsImage } from '@/components/shared/CmsImage';
import { JsonLd } from '@/components/shared/JsonLd';
import { EmptyState } from '@/components/ui/EmptyState';
import { Alert } from '@/components/ui/Alert';
import {
  formatPublicDateTime,
  getPublicEvents,
  getSchoolSettings,
  pageMetadata,
} from '@/lib/public-site';
import { buildEventJsonLd } from '@/lib/structured-data';

export const metadata = pageMetadata({
  title: 'Events',
  description: 'Upcoming school events — open days, performances, sports and parent meetings.',
  path: '/events',
});

export default async function EventsPage() {
  const [events, settings] = await Promise.all([
    getPublicEvents(),
    getSchoolSettings(),
  ]);

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Events', path: '/events' },
          ]}
        />
        {events.ok &&
          events.data.map((event) => (
            <JsonLd
              key={`event-jsonld-${event.id}`}
              data={buildEventJsonLd(event, settings.schoolName)}
            />
          ))}
        <PageHeader
          title="Upcoming Events"
          subtitle="Open days, performances, sports fixtures and parent meetings."
        />
        <p className="-mt-4 mb-8 text-sm text-neutral-500">
          Prefer a month-by-month view? See the{' '}
          <Link href="/calendar" className="font-medium text-primary-600 hover:underline">
            school calendar
          </Link>
          .
        </p>

        {!events.ok ? (
          <Alert variant="warning" title="Events are temporarily unavailable">
            We could not load the school calendar just now. Please check back
            shortly, or <Link href="/contact" className="underline">contact the school office</Link> for
            event details.
          </Alert>
        ) : events.data.length === 0 ? (
          <EmptyState
            headingLevel={2}
            title="No upcoming events scheduled"
            description="There are no public events on the calendar right now. New events are announced here and in our school news."
            action={
              <Link href="/news" className="btn-primary btn-sm">
                Read School News
              </Link>
            }
          />
        ) : (
          <ul className="space-y-6">
            {events.data.map((event) => (
              <li key={event.id} className="card overflow-hidden md:flex">
                {event.image_url && (
                  <CmsImage
                    src={event.image_url}
                    alt={event.title}
                    width={640}
                    height={480}
                    sizes="(max-width: 768px) 100vw, 256px"
                    className="w-full md:w-64 h-48 md:h-auto object-cover"
                  />
                )}
                <div className="card-padded">
                  <h2 className="text-xl font-semibold text-neutral-900 mb-2">
                    {event.title}
                  </h2>
                  <p className="text-sm text-neutral-500 mb-3">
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
                </div>
              </li>
            ))}
          </ul>
        )}
      </div>
    </PublicLayout>
  );
}
