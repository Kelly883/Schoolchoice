import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { CmsImage } from '@/components/shared/CmsImage';
import { EmptyState } from '@/components/ui/EmptyState';
import { Alert } from '@/components/ui/Alert';
import { formatPublicDate, getPublicNews, pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'School News',
  description: 'Latest news and announcements from our school.',
  path: '/news',
});

export default async function NewsPage() {
  const news = await getPublicNews();

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'School News', path: '/news' },
          ]}
        />
        <PageHeader
          title="School News"
          subtitle="Latest news and announcements from our school."
        />

        {!news.ok ? (
          <Alert variant="warning" title="News is temporarily unavailable">
            We could not load the latest news just now. Please check back
            shortly, or <Link href="/contact" className="underline">contact the school office</Link> if
            you need something urgently.
          </Alert>
        ) : news.data.length === 0 ? (
          <EmptyState
            headingLevel={2}
            title="No news published yet"
            description="When the school publishes news and announcements, they will appear here. In the meantime, see what is coming up on our events page."
            action={
              <Link href="/events" className="btn-primary btn-sm">
                View Upcoming Events
              </Link>
            }
          />
        ) : (
          <ul className="grid md:grid-cols-2 gap-6">
            {news.data.map((article) => (
              <li key={article.id} className="card overflow-hidden flex flex-col">
                {article.featured_image && (
                  <CmsImage
                    src={article.featured_image}
                    alt={article.title}
                    width={800}
                    height={450}
                    sizes="(max-width: 768px) 100vw, 50vw"
                    className="w-full h-48 object-cover"
                  />
                )}
                <div className="card-padded flex-1 flex flex-col">
                  {article.category && (
                    <p className="text-xs font-semibold uppercase tracking-wide text-primary-600 mb-2">
                      {article.category}
                    </p>
                  )}
                  <h2 className="text-xl font-semibold text-neutral-900 mb-2">
                    <Link href={`/news/${article.slug}`} className="hover:text-primary-600">
                      {article.title}
                    </Link>
                  </h2>
                  {article.published_at && (
                    <p className="text-sm text-neutral-500 mb-3">
                      <time dateTime={article.published_at}>
                        {formatPublicDate(article.published_at)}
                      </time>
                    </p>
                  )}
                  {article.excerpt && (
                    <p className="text-neutral-600 mb-4">{article.excerpt}</p>
                  )}
                  <Link
                    href={`/news/${article.slug}`}
                    className="mt-auto text-primary-600 hover:underline text-sm font-medium"
                    aria-label={`Read more: ${article.title}`}
                  >
                    Read more →
                  </Link>
                </div>
              </li>
            ))}
          </ul>
        )}
      </div>
    </PublicLayout>
  );
}
