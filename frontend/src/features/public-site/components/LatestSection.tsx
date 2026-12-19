import Link from 'next/link';
import {
  formatPublicDate,
  formatPublicDateTime,
  type PublicEvent,
  type PublicNewsArticle,
} from '@/lib/public-site';

/**
 * Latest news + upcoming events on the home page. Rendered only when the
 * public API returned content; when the backend is absent or nothing is
 * published yet the home page simply omits the section (the dedicated
 * /news and /events pages carry the honest empty/error states).
 */
export function LatestSection({
  news,
  events,
}: {
  news: PublicNewsArticle[];
  events: PublicEvent[];
}) {
  if (news.length === 0 && events.length === 0) return null;

  return (
    <section className="section bg-white" aria-labelledby="latest-heading">
      <div className="container-wide">
        <h2 id="latest-heading" className="text-3xl md:text-4xl font-bold text-neutral-900 mb-12 text-center">
          Latest at School
        </h2>
        <div className="grid md:grid-cols-2 gap-8">
          {news.length > 0 && (
            <div>
              <h3 className="text-2xl font-semibold text-neutral-900 mb-6">School News</h3>
              <ul className="space-y-4">
                {news.slice(0, 3).map((article) => (
                  <li key={article.id} className="card card-padded">
                    <Link href={`/news/${article.slug}`} className="text-lg font-semibold text-neutral-900 hover:text-primary-600">
                      {article.title}
                    </Link>
                    {article.published_at && (
                      <p className="text-sm text-neutral-500 mt-1">
                        <time dateTime={article.published_at}>
                          {formatPublicDate(article.published_at)}
                        </time>
                      </p>
                    )}
                    {article.excerpt && (
                      <p className="text-neutral-600 mt-2">{article.excerpt}</p>
                    )}
                  </li>
                ))}
              </ul>
              <Link href="/news" className="inline-block mt-4 text-primary-600 hover:underline text-sm font-medium">
                All school news →
              </Link>
            </div>
          )}
          {events.length > 0 && (
            <div>
              <h3 className="text-2xl font-semibold text-neutral-900 mb-6">Upcoming Events</h3>
              <ul className="space-y-4">
                {events.slice(0, 3).map((event) => (
                  <li key={event.id} className="card card-padded">
                    <p className="text-lg font-semibold text-neutral-900">{event.title}</p>
                    <p className="text-sm text-neutral-500 mt-1">
                      <time dateTime={event.event_date}>
                        {formatPublicDateTime(event.event_date)}
                      </time>
                      {event.location ? ` · ${event.location}` : ''}
                    </p>
                    {event.description && (
                      <p className="text-neutral-600 mt-2">{event.description}</p>
                    )}
                  </li>
                ))}
              </ul>
              <Link href="/events" className="inline-block mt-4 text-primary-600 hover:underline text-sm font-medium">
                All upcoming events →
              </Link>
            </div>
          )}
        </div>
      </div>
    </section>
  );
}
