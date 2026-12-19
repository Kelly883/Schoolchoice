import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { AdmissionApplicationForm } from '@/features/public-site/components/AdmissionApplicationForm';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Apply for Admission',
  description:
    'Apply online for a place — complete the admission application form in three steps.',
  path: '/admissions/apply',
});

export default function AdmissionsApplyPage() {
  return (
    <PublicLayout>
      <div className="container-narrow section">
        <PageHeader
          title="Apply for Admission"
          subtitle="Complete the online application form to begin your child's journey."
        />
        <AdmissionApplicationForm />
      </div>
    </PublicLayout>
  );
}
