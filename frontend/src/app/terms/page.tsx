import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { getSchoolSettings, pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Terms of Service',
  description: 'Terms for using our website, admissions and parent portal.',
  path: '/terms',
});

/**
 * Standard terms template. Bracketed items must be confirmed by the
 * school (legal entity, fee/refund rules, governing terms of enrolment)
 * before this is relied on as the school's final terms.
 */
export default async function TermsPage() {
  const settings = await getSchoolSettings();
  const name = settings.schoolName;

  const sections: { heading: string; body: React.ReactNode[] }[] = [
    {
      heading: 'About these terms',
      body: [
        <>
          These terms govern your use of the {name} website, online
          admissions and parent portal, operated by {name}
          {' '}[School to confirm: registered legal name and address]. By
          using these services you agree to these terms. Enrolment at the
          school is also subject to the school&apos;s admission offer and
          parent handbook [School to confirm: enrolment contract documents],
          which prevail over these website terms where they differ.
        </>,
      ],
    },
    {
      heading: 'Admissions',
      body: [
        'Submitting an application does not guarantee a place. Places are offered subject to availability, assessment and the documents listed in our admission requirements.',
        'Information you provide must be accurate and complete. The school may withdraw an offer or place obtained through materially false information.',
      ],
    },
    {
      heading: 'Fees and payments',
      body: [
        <>
          Current fees are published on our{' '}
          <Link href="/admissions/fees" className="text-primary-600 hover:underline">
            school fees page
          </Link>{' '}
          and invoiced to parents in the parent portal. Online payments are
          processed by Paystack and Flutterwave; a payment is complete only
          when confirmed by the payment provider and reflected on your
          invoice.
        </>,
        '[School to confirm: payment deadlines, late-payment policy, refund policy for withdrawals and overpayments, and notice period for fee changes.]',
      ],
    },
    {
      heading: 'Parent accounts',
      body: [
        'Parent portal accounts are personal. Keep your password confidential and notify the school immediately of any unauthorised use. You are responsible for activity under your account.',
        'The portal shows information about your own child(ren) only. Do not attempt to access other families\u2019 information or interfere with the service.',
      ],
    },
    {
      heading: 'Acceptable use',
      body: [
        'Do not misuse this website: no unlawful content, no attempts to breach security, no scraping or automated access that degrades the service, and no impersonation of the school, staff or other parents.',
        'Messages sent through the portal or contact form must be respectful and relevant to school matters.',
      ],
    },
    {
      heading: 'Content and intellectual property',
      body: [
        'Website content (text, photographs, logos and documents) belongs to the school or its licensors and may not be reused commercially without permission. News and gallery content is published for parents and prospective families.',
      ],
    },
    {
      heading: 'Availability and accuracy',
      body: [
        'We work to keep information on this site accurate and the service available, but we do not guarantee uninterrupted access. Event dates, fees and policies may change; the school office can confirm current details.',
      ],
    },
    {
      heading: 'Liability',
      body: [
        'Nothing in these terms limits liability that cannot be limited by law. Subject to that, the school is not liable for losses arising from use of, or inability to use, this website or portal, or from third-party payment services. [School to confirm: liability wording with legal adviser.]',
      ],
    },
    {
      heading: 'Privacy',
      body: [
        <>
          Personal information is handled as described in our{' '}
          <Link href="/privacy" className="text-primary-600 hover:underline">
            privacy policy
          </Link>
          .
        </>,
      ],
    },
    {
      heading: 'Changes and governing law',
      body: [
        'We may update these terms; the current version will be published on this page. Continued use after changes means you accept the updated terms.',
        '[School to confirm: governing law and dispute-resolution process, e.g. the laws of the Federal Republic of Nigeria.]',
      ],
    },
    {
      heading: 'Contact',
      body: [
        <>
          Questions about these terms: use our{' '}
          <Link href="/contact" className="text-primary-600 hover:underline">
            contact page
          </Link>
          {settings.contactEmail && (
            <>
              {' '}or email{' '}
              <a href={`mailto:${settings.contactEmail}`} className="text-primary-600 hover:underline">
                {settings.contactEmail}
              </a>
            </>
          )}
          .
        </>,
      ],
    },
  ];

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Terms of Service', path: '/terms' },
          ]}
        />
        <PageHeader
          title="Terms of Service"
          subtitle={`Terms for using the ${name} website, admissions and parent portal.`}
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
