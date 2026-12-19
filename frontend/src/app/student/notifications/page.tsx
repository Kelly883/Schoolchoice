'use client';

import { StudentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { NotificationsPanel } from '@/features/notifications/NotificationsPanel';

export default function StudentNotificationsPage() {
  return (
    <StudentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Notifications"
          subtitle="Announcements, assignments and school updates."
        />
        <NotificationsPanel />
      </div>
    </StudentLayout>
  );
}
