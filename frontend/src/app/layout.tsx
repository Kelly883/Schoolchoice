import type { Metadata } from 'next';
import { Inter, Playfair_Display } from 'next/font/google';

const inter = Inter({
  subsets: ['latin'],
  variable: '--font-sans',
  display: 'swap',
});

const playfair = Playfair_Display({
  subsets: ['latin'],
  variable: '--font-display',
  display: 'swap',
});

import '@/styles/globals.css';
import { AuthProvider } from '@/lib/auth/AuthContext';
import { ToastProvider } from '@/components/ui/Toast';
import { ClientErrorReporter } from '@/lib/client-errors';
import { getMetadataBase, getSiteUrl } from '@/lib/site-url';
import { getSchoolSettings } from '@/lib/public-site';

/**
 * Brand comes from the persisted school settings (Admin → Settings) via
 * the public settings endpoint, with a generic fallback when the backend
 * is unreachable or the school has not set its name yet.
 */
export async function generateMetadata(): Promise<Metadata> {
  const settings = await getSchoolSettings();
  const name = settings.schoolName;
  const description = `${name} offers early years, primary and secondary education. Explore our programmes, admissions, news and events, or book a school tour.`;
  return {
    metadataBase: getMetadataBase(),
    title: {
      default: `${name} — Excellence in Education`,
      template: `%s | ${name}`,
    },
    description,
    keywords: ['school', 'education', 'admissions', 'primary', 'secondary', 'Nigeria'],
    manifest: '/manifest.webmanifest',
    icons: {
      icon: [{ url: '/favicon.svg', type: 'image/svg+xml' }],
      shortcut: '/favicon.svg',
      apple: '/favicon.svg',
    },
    openGraph: {
      type: 'website',
      siteName: name,
      title: `${name} — Excellence in Education`,
      description,
      url: getSiteUrl(),
      images: [{ url: '/og-image.png', width: 1200, height: 630 }],
    },
    twitter: {
      card: 'summary_large_image',
      title: `${name} — Excellence in Education`,
      description,
      images: ['/og-image.png'],
    },
  };
}

export default function RootLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  return (
    <html lang="en" className={`${inter.variable} ${playfair.variable}`}>
      <body>
        <ToastProvider>
          <AuthProvider>{children}</AuthProvider>
        </ToastProvider>
        <ClientErrorReporter />
      </body>
    </html>
  );
}
