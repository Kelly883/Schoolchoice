import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { ContactSection } from '@/features/public-site/components/ContactSection';
import { getSchoolSettings, pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Contact Us',
  description: 'Contact the school office — address, phone, email and message form.',
  path: '/contact',
});

export default async function ContactPage() {
  const settings = await getSchoolSettings();

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Contact Us', path: '/contact' },
          ]}
        />
        <PageHeader
          title="Contact Us"
          subtitle={`Have questions? Get in touch with the ${settings.schoolName} team.`}
        />
        <ContactSection settings={settings} />
      </div>
    </PublicLayout>
  );
}
