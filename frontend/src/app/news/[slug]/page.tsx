import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { Alert } from '@/components/ui/Alert';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { CmsImage } from '@/components/shared/CmsImage';
import { JsonLd } from '@/components/shared/JsonLd';
import { buildArticleJsonLd } from '@/lib/structured-data';
import {
  formatPublicDate,
  getPublicNews,
  getPublicNewsArticle,
  getSchoolSettings,
} from '@/lib/public-site';
import { getSiteUrl } from '@/lib/site-url';

interface NewsArticlePageProps {
  params: Promise<{ slug: string }>;
}

/** Prerender published articles when the API is reachable at build time. */
export async function generateStaticParams() {
  const news = await getPublicNews();
  if (!news.ok) return [];
  return news.data.map((article) => ({ slug: article.slug }));
}

export async function generateMetadata({
  params,
}: NewsArticlePageProps): Promise<Metadata> {
  const { slug } = await params;
  const [result, settings] = await Promise.all([
    getPublicNewsArticle(slug),
    getSchoolSettings(),
  ]);

  if (result.status !== 'ok') {
    return {
      title: 'School News',
      description: 'Latest news and announcements from our school.',
    };
  }

  const { article } = result;
  const description =
    article.excerpt || article.content.replace(/\s+/g, ' ').slice(0, 160);
  const url = `${getSiteUrl()}/news/${article.slug}`;
  const images = article.featured_image
    ? [{ url: article.featured_image, alt: article.title }]
    : [{ url: '/og-image.png', width: 1200, height: 630 }];

  return {
    title: article.title,
    description,
    alternates: { canonical: url },
    openGraph: {
      type: 'article',
      siteName: settings.schoolName,
      title: article.title,
      description,
      url,
      publishedTime: article.published_at ?? undefined,
      images,
    },
    twitter: {
      card: 'summary_large_image',
      title: article.title,
      description,
      images: images.map((image) => image.url),
    },
  };
}

export default async function NewsArticlePage({ params }: NewsArticlePageProps) {
  const { slug } = await params;
  const [result, settings] = await Promise.all([
    getPublicNewsArticle(slug),
    getSchoolSettings(),
  ]);

  if (result.status === 'not-found') {
    notFound();
  }

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'School News', path: '/news' },
            ...(result.status === 'ok'
              ? [{ name: result.article.title }]
              : [{ name: 'Article' }]),
          ]}
        />
        {result.status === 'ok' && (
          <JsonLd
            data={buildArticleJsonLd(result.article, settings.schoolName)}
          />
        )}
        <p className="mb-6">
          <Link href="/news" className="text-primary-600 hover:underline text-sm font-medium">
            ← Back to school news
          </Link>
        </p>

        {result.status === 'unavailable' ? (
          <Alert variant="warning" title="This article is temporarily unavailable">
            We could not load this news article just now. Please try again
            shortly, or browse the <Link href="/news" className="underline">latest school news</Link>.
          </Alert>
        ) : (
          <article>
            {result.article.category && (
              <p className="text-xs font-semibold uppercase tracking-wide text-primary-600 mb-2">
                {result.article.category}
              </p>
            )}
            <h1 className="text-3xl md:text-4xl font-bold text-neutral-900 mb-3">
              {result.article.title}
            </h1>
            {result.article.published_at && (
              <p className="text-sm text-neutral-500 mb-8">
                Published{' '}
                <time dateTime={result.article.published_at}>
                  {formatPublicDate(result.article.published_at)}
                </time>
              </p>
            )}
            {result.article.featured_image && (
              <CmsImage
                src={result.article.featured_image}
                alt={result.article.title}
                width={1200}
                height={675}
                sizes="(max-width: 768px) 100vw, 768px"
                className="w-full rounded-lg object-cover mb-8"
                priority
              />
            )}
            <div className="space-y-4">
              {result.article.content
                .split(/\n{2,}/)
                .map((paragraph) => paragraph.trim())
                .filter(Boolean)
                .map((paragraph, index) => (
                  <p key={index} className="text-neutral-700 leading-relaxed whitespace-pre-line">
                    {paragraph}
                  </p>
                ))}
            </div>
          </article>
        )}
      </div>
    </PublicLayout>
  );
}
