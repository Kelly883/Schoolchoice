import type { MetadataRoute } from 'next';
import { getSchoolSettings } from '@/lib/public-site';

/**
 * Web app manifest. Brand name comes from persisted school settings
 * (same source as the root metadata); icons reference the existing
 * favicon/OG assets — no new icon files are invented.
 */
export default async function manifest(): Promise<MetadataRoute.Manifest> {
  const settings = await getSchoolSettings();
  return {
    name: settings.schoolName,
    short_name: settings.schoolName,
    description: `${settings.schoolName} — early years, primary and secondary education. Admissions, news, events and the school calendar.`,
    start_url: '/',
    display: 'standalone',
    background_color: '#f7f5f0',
    theme_color: '#2f655b',
    icons: [
      {
        src: '/favicon.svg',
        sizes: 'any',
        type: 'image/svg+xml',
        purpose: 'any',
      },
      {
        src: '/og-image.png',
        sizes: '1200x630',
        type: 'image/png',
        purpose: 'any',
      },
    ],
  };
}
