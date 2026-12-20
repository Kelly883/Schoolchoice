import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { TourBookingForm } from '@/features/public-site/components/TourBookingForm';
import { getSchoolSettings, pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Book a School Tour',
  description:
    'Visit our campus, meet our team and see classes in session. Book a school tour online.',
  path: '/school-tour',
});

export default async function SchoolTourPage() {
  const settings = await getSchoolSettings();

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Book a School Tour', path: '/school-tour' },
          ]}
        />
        <PageHeader
          title="Book a School Tour"
          subtitle={`See ${settings.schoolName} in person — tour the campus, look in on classes and ask our team anything.`}
        />

        <div className="grid lg:grid-cols-5 gap-8 items-start">
          <section className="lg:col-span-2 card card-padded">
            <h2 className="text-xl font-semibold text-neutral-900 mb-4">
              What to expect
            </h2>
            <ul className="space-y-3 text-neutral-600">
              <li>A guided walk around classrooms and school facilities.</li>
              <li>A chance to meet teachers and the admissions team.</li>
              <li>Answers on admissions, fees and the parent portal.</li>
            </ul>
            <p className="text-neutral-600 mt-4">
              Tell us your preferred date and time and the school office will
              confirm your visit. One booking per family per day, please.
            </p>
            {(settings.address || settings.contactPhone || settings.contactEmail) && (
              <address className="not-italic text-neutral-600 mt-4 space-y-1">
                {settings.address && <p>{settings.address}</p>}
                {settings.contactPhone && (
                  <p>
                    <a
                      href={`tel:${settings.contactPhone.replace(/[^+\d]/g, '')}`}
                      className="text-primary-600 hover:underline"
                    >
                      {settings.contactPhone}
                    </a>
                  </p>
                )}
                {settings.contactEmail && (
                  <p>
                    <a
                      href={`mailto:${settings.contactEmail}`}
                      className="text-primary-600 hover:underline"
                    >
                      {settings.contactEmail}
                    </a>
                  </p>
                )}
              </address>
            )}
            <p className="text-sm text-neutral-500 mt-4">
              Prefer to talk first?{' '}
              <Link href="/contact" className="text-primary-600 hover:underline">
                Contact the school office
              </Link>
              .
            </p>
          </section>

          <section className="lg:col-span-3 card card-padded" aria-labelledby="tour-form-heading">
            <h2 id="tour-form-heading" className="text-xl font-semibold text-neutral-900 mb-4">
              Request your visit
            </h2>
            <TourBookingForm />
          </section>
        </div>
      </div>
    </PublicLayout>
  );
}
