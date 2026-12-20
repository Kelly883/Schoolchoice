import type { MetadataRoute } from 'next';
import { getSiteUrl } from '@/lib/site-url';
import { getPublicNews } from '@/lib/public-site';

const publicRoutes: { path: string; priority: number; changeFrequency: MetadataRoute.Sitemap[number]['changeFrequency'] }[] = [
  { path: '', priority: 1, changeFrequency: 'weekly' },
  { path: '/about', priority: 0.8, changeFrequency: 'monthly' },
  { path: '/academics', priority: 0.8, changeFrequency: 'monthly' },
  { path: '/academics/early-years', priority: 0.7, changeFrequency: 'monthly' },
  { path: '/academics/primary', priority: 0.7, changeFrequency: 'monthly' },
  { path: '/academics/secondary', priority: 0.7, changeFrequency: 'monthly' },
  { path: '/admissions', priority: 0.9, changeFrequency: 'monthly' },
  { path: '/admissions/apply', priority: 0.9, changeFrequency: 'monthly' },
  { path: '/admissions/track', priority: 0.6, changeFrequency: 'monthly' },
  { path: '/admissions/requirements', priority: 0.8, changeFrequency: 'monthly' },
  { path: '/admissions/fees', priority: 0.8, changeFrequency: 'weekly' },
  { path: '/school-tour', priority: 0.8, changeFrequency: 'monthly' },
  { path: '/student-life', priority: 0.7, changeFrequency: 'monthly' },
  { path: '/facilities', priority: 0.7, changeFrequency: 'monthly' },
  { path: '/achievements', priority: 0.6, changeFrequency: 'weekly' },
  { path: '/gallery', priority: 0.6, changeFrequency: 'weekly' },
  { path: '/news', priority: 0.8, changeFrequency: 'weekly' },
  { path: '/events', priority: 0.8, changeFrequency: 'weekly' },
  { path: '/calendar', priority: 0.8, changeFrequency: 'weekly' },
  { path: '/contact', priority: 0.8, changeFrequency: 'monthly' },
  { path: '/faq', priority: 0.7, changeFrequency: 'monthly' },
  { path: '/privacy', priority: 0.3, changeFrequency: 'yearly' },
  { path: '/terms', priority: 0.3, changeFrequency: 'yearly' },
];

/**
 * All public routes, plus published news articles when the public API is
 * reachable. With the backend absent the sitemap still lists every
 * static public route.
 */
export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  const baseUrl = getSiteUrl();

  // No lastModified for static routes: we do not track their edit dates,
  // and stamping "now" on every request is a false freshness signal.
  const entries: MetadataRoute.Sitemap = publicRoutes.map((route) => ({
    url: `${baseUrl}${route.path}`,
    changeFrequency: route.changeFrequency,
    priority: route.priority,
  }));

  const news = await getPublicNews(100);
  if (news.ok) {
    for (const article of news.data) {
      const lastModified = article.updated_at || article.published_at;
      entries.push({
        url: `${baseUrl}/news/${article.slug}`,
        ...(lastModified ? { lastModified: new Date(lastModified) } : {}),
        changeFrequency: 'monthly',
        priority: 0.6,
      });
    }
  }

  return entries;
}
