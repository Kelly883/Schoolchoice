import { type ReactNode } from 'react';
import { PublicHeader } from './PublicHeader';
import { PublicFooter } from './PublicFooter';
import { getSchoolSettings } from '@/lib/public-site';
import { JsonLd } from '@/components/shared/JsonLd';
import { buildSchoolJsonLd } from '@/lib/structured-data';
import { WhatsAppButton } from '@/features/public-site/components/WhatsAppButton';

/**
 * Public site shell. Server component: school settings are fetched once
 * (ISR-cached, generic fallback when the backend is absent) and handed
 * to the header/footer so branding is settings-driven everywhere.
 */
export async function PublicLayout({ children }: { children: ReactNode }) {
  const settings = await getSchoolSettings();
  return (
    <div className="min-h-screen flex flex-col">
      <JsonLd data={buildSchoolJsonLd(settings)} />
      <a href="#main-content" className="skip-link">
        Skip to main content
      </a>
      <PublicHeader schoolName={settings.schoolName} />
      <main id="main-content" className="flex-1">
        {children}
      </main>
      <PublicFooter settings={settings} />
      <WhatsAppButton whatsappUrl={settings.whatsappUrl} />
    </div>
  );
}
