import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { EmptyState } from '@/components/ui/EmptyState';
import {
  formatPublicDate,
  formatPublicDateTime,
  getPublicEvents,
  getPublicNews,
  pageMetadata,
} from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Achievements',
  description:
    'Celebrating our students — achievement stories from school news and events.',
  path: '/achievements',
});

const ACHIEVEMENT_PATTERN =
  /achiev|award|winner|won\b|champion|competition|prize|medal|trophy|honou?r|excellence|graduat|scholarship/i;

/**
 * Achievements are derived from what the school has actually published:
 * news articles and events whose title/category mention awards,
 * competitions, graduation and similar milestones. Nothing is invented —
 * when nothing matches yet, the page says so and points to news/events.
 */
export default async function AchievementsPage() {
  const [news, events] = await Promise.all([getPublicNews(), getPublicEvents()]);

  const achievementNews = news.ok
    ? news.data.filter((article) =>
        ACHIEVEMENT_PATTERN.test(
          `${article.title} ${article.category ?? ''} ${article.excerpt ?? ''}`
        )
      )
    : [];
  const achievementEvents = events.ok
    ? events.data.filter((event) =>
        ACHIEVEMENT_PATTERN.test(`${event.title} ${event.description ?? ''}`)
      )
    : [];
  const hasContent = achievementNews.length > 0 || achievementEvents.length > 0;
  const apiUnavailable = !news.ok && !events.ok;

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Achievements', path: '/achievements' },
          ]}
        />
        <PageHeader
          title="Achievements"
          subtitle="Celebrating the milestones, awards and successes of our students and staff."
        />

        <section className="card card-padded mb-10">
          <h2 className="text-2xl font-bold text-neutral-900 mb-4">
            How we celebrate success
          </h2>
          <p className="text-neutral-600 leading-relaxed mb-4">
            We recognise achievement in many forms: academic progress,
            creativity, sport, leadership and service to the school
            community. Prize-giving, assemblies and school events give
            students regular moments to be celebrated in front of their
            peers and families.
          </p>
          <p className="text-neutral-600 leading-relaxed">
            The stories below come straight from our published school news
            and events, so what you read here is what the school has
            announced.
          </p>
        </section>

        {hasContent ? (
          <div className="space-y-10">
            {achievementNews.length > 0 && (
              <section aria-labelledby="achievement-news-heading">
                <h2 id="achievement-news-heading" className="text-2xl font-bold text-neutral-900 mb-6">
                  Achievement Stories
                </h2>
                <ul className="grid md:grid-cols-2 gap-6">
                  {achievementNews.map((article) => (
                    <li key={article.id} className="card card-padded">
                      <h3 className="text-xl font-semibold text-neutral-900 mb-2">
                        <Link href={`/news/${article.slug}`} className="hover:text-primary-600">
                          {article.title}
                        </Link>
                      </h3>
                      {article.published_at && (
                        <p className="text-sm text-neutral-500 mb-3">
                          <time dateTime={article.published_at}>
                            {formatPublicDate(article.published_at)}
                          </time>
                        </p>
                      )}
                      {article.excerpt && (
                        <p className="text-neutral-600">{article.excerpt}</p>
                      )}
                    </li>
                  ))}
                </ul>
              </section>
            )}
            {achievementEvents.length > 0 && (
              <section aria-labelledby="achievement-events-heading">
                <h2 id="achievement-events-heading" className="text-2xl font-bold text-neutral-900 mb-6">
                  Celebration Events
                </h2>
                <ul className="space-y-4">
                  {achievementEvents.map((event) => (
                    <li key={event.id} className="card card-padded">
                      <h3 className="text-xl font-semibold text-neutral-900 mb-2">
                        {event.title}
                      </h3>
                      <p className="text-sm text-neutral-500 mb-2">
                        <time dateTime={event.event_date}>
                          {formatPublicDateTime(event.event_date)}
                        </time>
                        {event.location ? ` · ${event.location}` : ''}
                      </p>
                      {event.description && (
                        <p className="text-neutral-600">{event.description}</p>
                      )}
                    </li>
                  ))}
                </ul>
              </section>
            )}
          </div>
        ) : (
          <EmptyState
            headingLevel={2}
            title={
              apiUnavailable
                ? 'Achievement stories are temporarily unavailable'
                : 'No achievement stories published yet'
            }
            description={
              apiUnavailable
                ? 'We could not load school news and events just now. Please check back shortly.'
                : 'When the school publishes award, competition or graduation stories in its news and events, they will be celebrated here.'
            }
            action={
              <div className="flex flex-col sm:flex-row gap-3 justify-center">
                <Link href="/news" className="btn-primary btn-sm">
                  Read School News
                </Link>
                <Link href="/events" className="btn-outline btn-sm">
                  View Events
                </Link>
              </div>
            }
          />
        )}
      </div>
    </PublicLayout>
  );
}
