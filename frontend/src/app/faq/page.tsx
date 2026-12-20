import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { getSchoolSettings, pageMetadata } from '@/lib/public-site';
import { JsonLd } from '@/components/shared/JsonLd';
import { buildFaqJsonLd } from '@/lib/structured-data';

export const metadata = pageMetadata({
  title: 'Frequently Asked Questions',
  description:
    'Answers about admissions, school fees, the parent portal and booking a school tour.',
  path: '/faq',
});

interface FaqItem {
  question: string;
  answer: React.ReactNode;
  /** Plain-text equivalent of `answer` for FAQPage JSON-LD. Keep in sync. */
  answerText: string;
}

export default async function FaqPage() {
  const settings = await getSchoolSettings();
  const contactLink = (
    <Link href="/contact" className="text-primary-600 hover:underline">
      contact the school office
    </Link>
  );

  const sections: { heading: string; items: FaqItem[] }[] = [
    {
      heading: 'Admissions',
      items: [
        {
          question: 'How do I apply for a place?',
          answerText:
            'Complete the online application form with your child’s details. You will receive an application number immediately — keep it safe, as you will need it (with the email address you applied with) to track your application.',
          answer: (
            <>
              Complete the{' '}
              <Link href="/admissions/apply" className="text-primary-600 hover:underline">
                online application form
              </Link>{' '}
              with your child&apos;s details. You will receive an application
              number immediately — keep it safe, as you will need it (with
              the email address you applied with) to track your application.
            </>
          ),
        },
        {
          question: 'What documents do I need?',
          answerText:
            'Typically your child’s birth certificate, recent passport photographs, immunisation/medical records, the most recent school report (for primary and secondary entry) and a valid parent/guardian ID. See the admission requirements checklist on the admissions pages.',
          answer: (
            <>
              Typically your child&apos;s birth certificate, recent
              passport photographs, immunisation/medical records, the most
              recent school report (for primary and secondary entry) and a
              valid parent/guardian ID. See the full{' '}
              <Link href="/admissions/requirements" className="text-primary-600 hover:underline">
                admission requirements
              </Link>{' '}
              checklist.
            </>
          ),
        },
        {
          question: 'How do I check the status of my application?',
          answerText:
            'Use the application tracker with your application number and the email address on the application. For your child’s privacy, both are required.',
          answer: (
            <>
              Use the{' '}
              <Link href="/admissions/track" className="text-primary-600 hover:underline">
                application tracker
              </Link>{' '}
              with your application number and the email address on the
              application. For your child&apos;s privacy, both are required.
            </>
          ),
        },
        {
          question: 'When should I apply?',
          answerText:
            'Applications are accepted through the year, subject to places in the class you are applying for. Applying early gives the best chance of a place — contact the school office to ask about availability for a specific class.',
          answer: (
            <>
              Applications are accepted through the year, subject to places
              in the class you are applying for. Applying early gives the
              best chance of a place — {contactLink} to ask about
              availability for a specific class.
            </>
          ),
        },
        {
          question: 'Can my child join mid-term?',
          answerText:
            'Mid-term entry depends on places and your child’s previous schooling. Submit an application and the admissions team will advise on assessment and start dates.',
          answer: (
            <>
              Mid-term entry depends on places and your child&apos;s
              previous schooling. Submit an application and the admissions
              team will advise on assessment and start dates.
            </>
          ),
        },
      ],
    },
    {
      heading: 'School Fees',
      items: [
        {
          question: 'How much are school fees?',
          answerText:
            'The current schedule is published on the school fees page, by class and academic session. If the schedule for your child’s class is not listed yet, contact the school office for the current figures.',
          answer: (
            <>
              The current schedule is published on our{' '}
              <Link href="/admissions/fees" className="text-primary-600 hover:underline">
                school fees page
              </Link>
              , by class and academic session. If the schedule for your
              child&apos;s class is not listed yet, {contactLink} for the
              current figures.
            </>
          ),
        },
        {
          question: 'How do I pay fees?',
          answerText:
            'Once your child is admitted, invoices appear in the parent portal. You can pay online by card or bank transfer through Paystack or Flutterwave, and a receipt is issued for every successful payment.',
          answer: (
            <>
              Once your child is admitted, invoices appear in the parent
              portal. You can pay online by card or bank transfer through
              Paystack or Flutterwave, and a receipt is issued for every
              successful payment.
            </>
          ),
        },
        {
          question: 'Can I pay in instalments?',
          answerText:
            'Part-payments are accepted up to the invoice balance, and the remaining balance stays visible in the parent portal. For a structured payment plan, contact the school office.',
          answer: (
            <>
              Part-payments are accepted up to the invoice balance, and the
              remaining balance stays visible in the parent portal. For a
              structured payment plan, {contactLink}.
            </>
          ),
        },
      ],
    },
    {
      heading: 'Parent Portal',
      items: [
        {
          question: 'What can I see in the parent portal?',
          answerText:
            'Your child’s attendance, published results, fee invoices and payment receipts, school announcements, timetable and documents shared by the school — plus messaging with the school office.',
          answer: (
            <>
              Your child&apos;s attendance, published results, fee invoices
              and payment receipts, school announcements, timetable and
              documents shared by the school — plus messaging with the
              school office.
            </>
          ),
        },
        {
          question: 'How do I get a parent account?',
          answerText:
            'Register with the email address the school has for you and verify your email. If your children do not appear after logging in, contact the school office so we can link your account to your child’s record.',
          answer: (
            <>
              <Link href="/register" className="text-primary-600 hover:underline">
                Register
              </Link>{' '}
              with the email address the school has for you and verify your
              email. If your children do not appear after logging in,{' '}
              {contactLink} so we can link your account to your child&apos;s
              record.
            </>
          ),
        },
        {
          question: 'I forgot my password. What do I do?',
          answerText:
            'Use the password reset page and follow the link sent to your email address.',
          answer: (
            <>
              Use the{' '}
              <Link href="/reset-password" className="text-primary-600 hover:underline">
                password reset page
              </Link>{' '}
              and follow the link sent to your email address.
            </>
          ),
        },
      ],
    },
    {
      heading: 'Visiting the School',
      items: [
        {
          question: 'Can I visit before applying?',
          answerText:
            'Yes — we encourage it. Book a school tour with your preferred date and time, and the school office will confirm your visit.',
          answer: (
            <>
              Yes — we encourage it.{' '}
              <Link href="/school-tour" className="text-primary-600 hover:underline">
                Book a school tour
              </Link>{' '}
              with your preferred date and time, and the school office will
              confirm your visit.
            </>
          ),
        },
        {
          question: 'Where is the school located?',
          answerText: settings.address
            ? `${settings.address}. You are welcome to visit by appointment.`
            : 'Please contact the school office for directions and to arrange a visit.',
          answer: settings.address ? (
            <>{settings.address}. You are welcome to visit by appointment.</>
          ) : (
            <>
              Please {contactLink} for directions and to arrange a visit.
            </>
          ),
        },
        {
          question: 'How do I contact the school?',
          answerText:
            'Use the contact form on the contact page' +
            (settings.contactEmail ? `, email ${settings.contactEmail}` : '') +
            (settings.contactPhone ? ` or call ${settings.contactPhone}` : '') +
            '.',
          answer: (
            <>
              Use the{' '}
              <Link href="/contact" className="text-primary-600 hover:underline">
                contact form
              </Link>
              {settings.contactEmail && (
                <>
                  , email{' '}
                  <a href={`mailto:${settings.contactEmail}`} className="text-primary-600 hover:underline">
                    {settings.contactEmail}
                  </a>
                </>
              )}
              {settings.contactPhone && (
                <>
                  {' '}or call{' '}
                  <a
                    href={`tel:${settings.contactPhone.replace(/[^+\d]/g, '')}`}
                    className="text-primary-600 hover:underline"
                  >
                    {settings.contactPhone}
                  </a>
                </>
              )}
              .
            </>
          ),
        },
      ],
    },
  ];

  return (
    <PublicLayout>
      <JsonLd
        data={buildFaqJsonLd(
          sections.flatMap((section) =>
            section.items.map((item) => ({
              question: item.question,
              answerText: item.answerText,
            }))
          )
        )}
      />
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Frequently Asked Questions', path: '/faq' },
          ]}
        />
        <PageHeader
          title="Frequently Asked Questions"
          subtitle="Admissions, fees, the parent portal and visiting the school."
        />

        <div className="space-y-10">
          {sections.map((section) => (
            <section key={section.heading} aria-label={section.heading}>
              <h2 className="text-2xl font-bold text-neutral-900 mb-4">
                {section.heading}
              </h2>
              <div className="space-y-4">
                {section.items.map((item) => (
                  <details key={item.question} className="card card-padded group">
                    <summary className="text-lg font-semibold text-neutral-900 cursor-pointer">
                      {item.question}
                    </summary>
                    <p className="text-neutral-600 mt-3 leading-relaxed">{item.answer}</p>
                  </details>
                ))}
              </div>
            </section>
          ))}
        </div>

        <section className="card card-padded mt-10 text-center">
          <h2 className="text-2xl font-bold text-neutral-900 mb-3">
            Still have a question?
          </h2>
          <p className="text-neutral-600 mb-6">
            Our admissions team is happy to help.
          </p>
          <div className="flex flex-col sm:flex-row gap-3 justify-center">
            <Link href="/contact" className="btn-primary btn-sm">
              Contact Us
            </Link>
            <Link href="/school-tour" className="btn-outline btn-sm">
              Book a School Tour
            </Link>
          </div>
        </section>
      </div>
    </PublicLayout>
  );
}
