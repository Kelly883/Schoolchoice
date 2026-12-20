import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Admission Requirements',
  description:
    'Documents and steps required to apply for admission — early years, primary and secondary.',
  path: '/admissions/requirements',
});

const documentGroups = [
  {
    heading: 'For every application',
    items: [
      'Completed online application form',
      "Child's birth certificate (original sighted, copy submitted)",
      'Two recent passport-sized photographs of the child',
      'Immunisation / medical records',
      'Valid parent or guardian identification',
      'Proof of home address',
    ],
  },
  {
    heading: 'Primary and secondary entry (in addition)',
    items: [
      "Most recent school report card / transcript from the child's current school",
      'Transfer certificate or letter from the previous school, where applicable',
      'Any relevant learning-support or medical information the school should know about',
    ],
  },
];

const steps = [
  {
    title: 'Apply online',
    description:
      'Submit the application form and note your application number for tracking.',
    href: '/admissions/apply',
    linkLabel: 'Start an application',
  },
  {
    title: 'Submit documents',
    description:
      'Bring or upload the documents listed above. The admissions office will tell you if anything is missing.',
    href: '/contact',
    linkLabel: 'Ask the admissions office',
  },
  {
    title: 'Assessment and interview',
    description:
      'Depending on the class, your child may be invited for a short assessment and you for a meeting with the school.',
    href: '/school-tour',
    linkLabel: 'Visit the school first',
  },
  {
    title: 'Offer and fees',
    description:
      'Successful applicants receive an offer and a fee invoice in the parent portal. Accepting the place and paying fees completes enrolment.',
    href: '/admissions/fees',
    linkLabel: 'See the fee schedule',
  },
];

export default function AdmissionsRequirementsPage() {
  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Admissions', path: '/admissions' },
            { name: 'Admission Requirements', path: '/admissions/requirements' },
          ]}
        />
        <PageHeader
          title="Admission Requirements"
          subtitle="What you need to apply, and the steps from application to enrolment."
        />

        <div className="grid md:grid-cols-2 gap-6 mb-10">
          {documentGroups.map((group) => (
            <section key={group.heading} className="card card-padded">
              <h2 className="text-xl font-semibold text-neutral-900 mb-4">
                {group.heading}
              </h2>
              <ul className="space-y-3">
                {group.items.map((item) => (
                  <li key={item} className="flex items-start gap-3">
                    <span className="w-2 h-2 mt-2 bg-secondary-500 rounded-full shrink-0" aria-hidden="true" />
                    <span className="text-neutral-600">{item}</span>
                  </li>
                ))}
              </ul>
            </section>
          ))}
        </div>

        <section className="mb-10">
          <h2 className="text-2xl font-bold text-neutral-900 mb-6">How admission works</h2>
          <ol className="space-y-4">
            {steps.map((step, index) => (
              <li key={step.title} className="card card-padded flex gap-4">
                <span
                  className="w-10 h-10 bg-primary-600 text-white rounded-full flex items-center justify-center font-bold shrink-0"
                  aria-hidden="true"
                >
                  {index + 1}
                </span>
                <div>
                  <h3 className="text-lg font-semibold text-neutral-900 mb-1">{step.title}</h3>
                  <p className="text-neutral-600 mb-2">{step.description}</p>
                  <Link href={step.href} className="text-primary-600 hover:underline text-sm font-medium">
                    {step.linkLabel} →
                  </Link>
                </div>
              </li>
            ))}
          </ol>
        </section>

        <section className="card card-padded">
          <h2 className="text-2xl font-bold text-neutral-900 mb-4">Good to know</h2>
          <ul className="space-y-3 text-neutral-600">
            <li>
              Age placement follows the class structure on our{' '}
              <Link href="/academics" className="text-primary-600 hover:underline">
                academics pages
              </Link>{' '}
              (early years from age 3, primary from age 6, secondary from
              age 12); the school may assess readiness for the class applied
              for.
            </li>
            <li>
              Places are offered subject to availability in each class.
              Applying does not guarantee a place.
            </li>
            <li>
              You can check your application at any time with the{' '}
              <Link href="/admissions/track" className="text-primary-600 hover:underline">
                application tracker
              </Link>{' '}
              using your application number and email address.
            </li>
            <li>
              If any document is unavailable,{' '}
              <Link href="/contact" className="text-primary-600 hover:underline">
                contact the admissions office
              </Link>{' '}
              — do not let paperwork stop you from applying.
            </li>
          </ul>
        </section>
      </div>
    </PublicLayout>
  );
}
