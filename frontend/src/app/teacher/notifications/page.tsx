'use client';

import { TeacherLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { NotificationsPanel } from '@/features/notifications/NotificationsPanel';

export default function TeacherNotificationsPage() {
  return (
    <TeacherLayout>
      <div className="space-y-6">
        <PageHeader
          title="Notifications"
          subtitle="Announcements, assignments and school updates."
        />
        <NotificationsPanel />
      </div>
    </TeacherLayout>
  );
}
