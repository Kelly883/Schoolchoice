import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { getSchoolSettings, pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Privacy Policy',
  description: 'How we collect, use and protect personal information.',
  path: '/privacy',
});

/**
 * Standard privacy template. Bracketed items must be confirmed by the
 * school (legal entity, retention periods, data-protection contact)
 * before this is relied on as the school's final policy.
 */
export default async function PrivacyPage() {
  const settings = await getSchoolSettings();
  const name = settings.schoolName;

  const sections: { heading: string; body: React.ReactNode[] }[] = [
    {
      heading: 'Who we are',
      body: [
        <>
          This website and parent portal are operated by {name}
          {' '}[School to confirm: registered legal name and address of the
          school/proprietor]. Questions about this policy can be sent
          through our{' '}
          <Link href="/contact" className="text-primary-600 hover:underline">
            contact page
          </Link>
          {settings.contactEmail && (
            <>
              {' '}or to{' '}
              <a href={`mailto:${settings.contactEmail}`} className="text-primary-600 hover:underline">
                {settings.contactEmail}
              </a>
            </>
          )}
          .
        </>,
      ],
    },
    {
      heading: 'Information we collect',
      body: [
        'Admission applications: parent/guardian contact details and the child\u2019s name, date of birth and previous schooling, plus documents you submit for admission.',
        'Parent accounts: name, email address, phone number and address, used to give you access to your child\u2019s school information.',
        'School records: attendance, results, fee invoices, payments and receipts, and messages exchanged with the school.',
        'Contact and tour requests: the details you send us so we can respond and arrange your visit.',
        'Technical information: basic log data (such as IP address and browser type) needed to operate and secure the service.',
      ],
    },
    {
      heading: 'How we use information',
      body: [
        'To process admission applications and communicate decisions.',
        'To provide education services: class placement, attendance, assessment and reporting to parents.',
        'To invoice and collect school fees and issue receipts. Card and bank payments are processed by our payment partners (Paystack and Flutterwave); we do not store your full card details.',
        'To send school announcements and respond to messages and enquiries.',
        'To meet legal, regulatory and safeguarding obligations [School to confirm: applicable education authority reporting].',
      ],
    },
    {
      heading: 'Sharing information',
      body: [
        'We do not sell personal information. We share it only with: service providers who help us run the school platform and payments; education or government authorities where required by law; and emergency or medical services where a child\u2019s welfare requires it.',
        '[School to confirm: any other processors, e.g. SMS/email providers, and whether data is stored outside Nigeria.]',
      ],
    },
    {
      heading: 'Children\u2019s information',
      body: [
        'Information about children is provided by parents/guardians and school staff and is used only for education, welfare and administration. Access in the parent portal is limited to the child\u2019s own parent/guardian account.',
      ],
    },
    {
      heading: 'Security',
      body: [
        'Accounts are protected by passwords and email verification, access is role-based, and documents are served only to authorised users. No system is perfectly secure; please keep your password private and tell us promptly about any suspected misuse.',
      ],
    },
    {
      heading: 'How long we keep information',
      body: [
        '[School to confirm: retention periods for unsuccessful applications, student records after leaving, financial records, and contact/tour enquiries.] Records are deleted or anonymised when they are no longer needed for the purposes above or required by law.',
      ],
    },
    {
      heading: 'Your rights',
      body: [
        'Subject to applicable law (including the Nigeria Data Protection Act), you may ask to access, correct or delete your personal information, and object to or restrict certain processing. Contact us through the contact page and we will respond within a reasonable time [School to confirm: data-protection contact and response timeframe].',
      ],
    },
    {
      heading: 'Cookies',
      body: [
        'We use only the storage needed to keep you signed in and remember your preferences. We do not use advertising trackers on this site [School to confirm: analytics tools, if any are added].',
      ],
    },
    {
      heading: 'Changes to this policy',
      body: [
        'We may update this policy as the school\u2019s services change. The current version will always be published on this page, with significant changes announced to parents.',
      ],
    },
  ];

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Privacy Policy', path: '/privacy' },
          ]}
        />
        <PageHeader
          title="Privacy Policy"
          subtitle={`How ${name} collects, uses and protects personal information.`}
        />
        <div className="space-y-8">
          {sections.map((section) => (
            <section key={section.heading}>
              <h2 className="text-2xl font-bold text-neutral-900 mb-3">{section.heading}</h2>
              {section.body.map((paragraph, index) => (
                <p key={index} className="text-neutral-600 leading-relaxed mb-3">
                  {paragraph}
                </p>
              ))}
            </section>
          ))}
        </div>
      </div>
    </PublicLayout>
  );
}
