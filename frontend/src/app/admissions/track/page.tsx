import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { ApplicationTracker } from '@/features/public-site/components/ApplicationTracker';
import { pageMetadata } from '@/lib/public-site';

export const metadata = pageMetadata({
  title: 'Track Your Application',
  description:
    'Check your admission application status with your application number and email address.',
  path: '/admissions/track',
});

export default function AdmissionsTrackPage() {
  return (
    <PublicLayout>
      <div className="container-narrow section">
        <PageHeader
          title="Track Your Application"
          subtitle="Enter your application number and the email address you applied with to check the status of your admission."
        />
        <ApplicationTracker />
      </div>
    </PublicLayout>
  );
}
