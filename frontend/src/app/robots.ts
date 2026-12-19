import type { MetadataRoute } from 'next';
import { getSiteUrl } from '@/lib/site-url';

export default function robots(): MetadataRoute.Robots {
  const baseUrl = getSiteUrl();

  return {
    rules: [
      {
        userAgent: '*',
        allow: '/',
        // Authenticated areas and auth flows are not for indexing.
        disallow: [
          '/admin/',
          '/parent/',
          '/teacher/',
          '/student/',
          '/api/',
          '/payments/',
          '/login',
          '/register',
          '/reset-password',
          '/verify-email',
        ],
      },
    ],
    sitemap: `${baseUrl}/sitemap.xml`,
  };
}
