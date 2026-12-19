import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { EmptyState } from '@/components/ui/EmptyState';
import { Alert } from '@/components/ui/Alert';
import {
  formatPublicDateTime,
  getPublicEvents,
  pageMetadata,
} from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Events',
  description: 'Upcoming school events — open days, performances, sports and parent meetings.',
  path: '/events',
});

export default async function EventsPage() {
  const events = await getPublicEvents();

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <PageHeader
          title="Upcoming Events"
          subtitle="Open days, performances, sports fixtures and parent meetings."
        />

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
                  // CMS-uploaded image on the school API host; next/image
                  // remote patterns are deploy-configured, so use <img>.
                  // eslint-disable-next-line @next/next/no-img-element
                  <img
                    src={event.image_url}
                    alt={event.title}
                    className="w-full md:w-64 h-48 md:h-auto object-cover"
                    loading="lazy"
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
