import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Admissions',
  description: 'How to apply — application steps, requirements, fees and tracking your application.',
  path: '/admissions',
});

export default function AdmissionsPage() {
  const steps = [
    {
      number: 1,
      title: 'Explore Our School',
      description: 'Browse our academic programs, facilities, and student life. Schedule a tour anytime.',
      href: '/school-tour',
    },
    {
      number: 2,
      title: 'Submit Application',
      description: 'Complete our online application form with your child\'s details.',
      href: '/admissions/apply',
    },
    {
      number: 3,
      title: 'Submit Documents',
      description: 'Provide the required documents: birth certificate, immunisation records, recent photos and previous school reports where applicable.',
      href: '/admissions/requirements',
    },
    {
      number: 4,
      title: 'Assessment & Offer',
      description: 'Depending on the class, your child may be invited for a short assessment. Successful applicants receive an offer of a place.',
      href: '/admissions/requirements',
    },
    {
      number: 5,
      title: 'Accept & Pay Fees',
      description: 'Accept the offer and pay the invoiced fees through the parent portal to complete enrolment.',
      href: '/admissions/fees',
    },
  ];

  const requirements = [
    'Completed application form',
    'Child\'s birth certificate (original + copy)',
    'Recent passport-sized photos (2)',
    'Vaccination/Medical records',
    'Proof of residence',
    'Parent\'s valid ID',
  ];

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Admissions', path: '/admissions' },
          ]}
        />
        <PageHeader
          title="Admissions"
          subtitle="Begin your child's journey with us. Learn about our admission process and requirements."
        />

        <div className="mb-12">
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">Admission Process</h2>
          <div className="space-y-6">
            {steps.map((step) => (
              <div key={step.number} className="flex flex-col md:flex-row items-start gap-6 p-6 card card-padded">
                <div className="w-12 h-12 bg-primary-600 text-white rounded-full flex items-center justify-center font-bold text-xl flex-shrink-0">
                  {step.number}
                </div>
                <div>
                  <h3 className="text-xl font-semibold text-neutral-900 mb-2">{step.title}</h3>
                  <p className="text-neutral-600 mb-3">{step.description}</p>
                  <Link
                    href={step.href}
                    className="text-primary-600 hover:underline text-sm font-medium"
                  >
                    Learn more →
                  </Link>
                </div>
              </div>
            ))}
          </div>
        </div>

        <div className="grid md:grid-cols-2 gap-8">
          <section>
            <h2 className="text-2xl font-bold text-neutral-900 mb-6">Admission Requirements</h2>
            <div className="card card-padded">
              <ul className="space-y-3">
                {requirements.map((req) => (
                  <li key={req} className="flex items-center gap-3">
                    <span className="w-2 h-2 bg-secondary-500 rounded-full" />
                    <span className="text-neutral-600">{req}</span>
                  </li>
                ))}
              </ul>
            </div>
          </section>

          <section>
            <h2 className="text-2xl font-bold text-neutral-900 mb-6">Quick Links</h2>
            <div className="space-y-4">
              <Link href="/admissions/apply" className="card card-padded hover:shadow-lg transition-shadow">
                <h3 className="text-lg font-semibold text-neutral-900 mb-2">Apply Now</h3>
                <p className="text-neutral-600 text-sm">Start your application online</p>
              </Link>
              <Link href="/admissions/requirements" className="card card-padded hover:shadow-lg transition-shadow">
                <h3 className="text-lg font-semibold text-neutral-900 mb-2">Requirements</h3>
                <p className="text-neutral-600 text-sm">View complete document checklist</p>
              </Link>
              <Link href="/admissions/fees" className="card card-padded hover:shadow-lg transition-shadow">
                <h3 className="text-lg font-semibold text-neutral-900 mb-2">Fees</h3>
                <p className="text-neutral-600 text-sm">Tuition and fee schedule</p>
              </Link>
              <Link href="/admissions/track" className="card card-padded hover:shadow-lg transition-shadow">
                <h3 className="text-lg font-semibold text-neutral-900 mb-2">Track Application</h3>
                <p className="text-neutral-600 text-sm">Check your application status</p>
              </Link>
            </div>
          </section>
        </div>

        <section className="mt-12">
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">When to Apply</h2>
          <div className="card card-padded">
            <p className="text-neutral-600 leading-relaxed mb-4">
              Applications are accepted through the year, subject to places
              in the class you are applying for. Applying early gives the
              best chance of a place for the coming term or session.
            </p>
            <p className="text-neutral-600 leading-relaxed">
              After you apply, keep your application number safe — you can{' '}
              <Link href="/admissions/track" className="text-primary-600 hover:underline">
                track your application
              </Link>{' '}
              at any time, and the admissions team will contact you about
              documents, assessment and decisions.
            </p>
          </div>
        </section>
      </div>
    </PublicLayout>
  );
}