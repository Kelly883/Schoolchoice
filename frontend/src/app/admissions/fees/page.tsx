import Link from 'next/link';
import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Breadcrumbs } from '@/components/shared/Breadcrumbs';
import { EmptyState } from '@/components/ui/EmptyState';
import { Alert } from '@/components/ui/Alert';
import {
  formatPublicDate,
  getPublicFeeStructures,
  getSchoolSettings,
  pageMetadata,
  type PublicFeeStructure,
} from '@/lib/public-site';
import { formatMoney } from '@/lib/utils/money';

export const metadata = pageMetadata({
  title: 'School Fees',
  description:
    'Current school fee schedule by class and academic session, and how fees are paid.',
  path: '/admissions/fees',
});

function groupLabel(fee: PublicFeeStructure): string {
  const parts = [fee.academic_session_name, fee.class_name].filter(Boolean);
  return parts.length > 0 ? parts.join(' · ') : 'All classes';
}

export default async function AdmissionsFeesPage() {
  const [fees, settings] = await Promise.all([
    getPublicFeeStructures(),
    getSchoolSettings(),
  ]);

  const groups = new Map<string, PublicFeeStructure[]>();
  if (fees.ok) {
    for (const fee of fees.data) {
      const label = groupLabel(fee);
      groups.set(label, [...(groups.get(label) ?? []), fee]);
    }
  }

  return (
    <PublicLayout>
      <div className="container-narrow section">
        <Breadcrumbs
          items={[
            { name: 'Home', path: '/' },
            { name: 'Admissions', path: '/admissions' },
            { name: 'School Fees', path: '/admissions/fees' },
          ]}
        />
        <PageHeader
          title="School Fees"
          subtitle="Our current fee schedule, published from the same fee structures parents are invoiced from."
        />

        {!fees.ok ? (
          <Alert variant="warning" title="Fee schedule is temporarily unavailable">
            We could not load the current fee schedule just now. Please{' '}
            <Link href="/contact" className="underline">contact the school office</Link>{' '}
            for up-to-date fees, or check back shortly.
          </Alert>
        ) : fees.data.length === 0 ? (
          <EmptyState
            headingLevel={2}
            title="Fee schedule not published yet"
            description="The school has not published its fee schedule online yet. Contact the school office for current fees for your child's class, or start an application and we will confirm fees with your offer."
            action={
              <div className="flex flex-col sm:flex-row gap-3 justify-center">
                <Link href="/contact" className="btn-primary btn-sm">
                  Ask About Fees
                </Link>
                <Link href="/admissions/apply" className="btn-outline btn-sm">
                  Apply for Admission
                </Link>
              </div>
            }
          />
        ) : (
          <div className="space-y-10">
            {[...groups.entries()].map(([label, groupFees]) => (
              <section key={label} aria-label={`Fees: ${label}`}>
                <h2 className="text-2xl font-bold text-neutral-900 mb-4">{label}</h2>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th scope="col">Fee</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Due date</th>
                        <th scope="col">Notes</th>
                      </tr>
                    </thead>
                    <tbody>
                      {groupFees.map((fee) => (
                        <tr key={fee.id}>
                          <th scope="row" className="font-medium text-neutral-900">
                            {fee.name}
                            {fee.is_recurring && (
                              <span className="badge badge-neutral ml-2">Recurring</span>
                            )}
                          </th>
                          <td>{formatMoney(fee.amount)}</td>
                          <td>{fee.due_date ? formatPublicDate(fee.due_date) : '—'}</td>
                          <td className="text-neutral-600">{fee.description || '—'}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </section>
            ))}
          </div>
        )}

        <section className="card card-padded mt-10">
          <h2 className="text-2xl font-bold text-neutral-900 mb-4">How fees are paid</h2>
          <ul className="space-y-3 text-neutral-600">
            <li>
              After admission, parents receive an invoice for their child in
              the parent portal, based on the fee schedule above.
            </li>
            <li>
              Invoices can be paid online by card or bank transfer through
              our payment partners (Paystack and Flutterwave), and a receipt
              is issued for every successful payment.
            </li>
            <li>
              Part-payments are accepted up to the invoice balance; the
              remaining balance stays visible in the parent portal.
            </li>
            <li>
              Questions about a specific invoice or payment plan?{' '}
              {settings.contactEmail ? (
                <>
                  Email{' '}
                  <a href={`mailto:${settings.contactEmail}`} className="text-primary-600 hover:underline">
                    {settings.contactEmail}
                  </a>{' '}
                  or use the{' '}
                </>
              ) : (
                'Use the '
              )}
              <Link href="/contact" className="text-primary-600 hover:underline">
                contact form
              </Link>
              .
            </li>
          </ul>
          <div className="flex flex-col sm:flex-row gap-3 mt-6">
            <Link href="/admissions/apply" className="btn-primary btn-sm">
              Apply for Admission
            </Link>
            <Link href="/admissions/requirements" className="btn-outline btn-sm">
              Admission Requirements
            </Link>
          </div>
        </section>
      </div>
    </PublicLayout>
  );
}
