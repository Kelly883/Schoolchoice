import { PublicLayout } from '@/components/layout/PublicLayout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Spinner } from '@/components/ui/Spinner';

export default function CalendarLoading() {
  return (
    <PublicLayout>
      <div className="container-narrow section" aria-busy="true">
        <PageHeader
          title="School Calendar"
          subtitle="Published events and term dates for the academic year."
        />
        <div className="flex items-center gap-3 text-neutral-600" role="status">
          <Spinner /> Loading calendar…
        </div>
      </div>
    </PublicLayout>
  );
}
