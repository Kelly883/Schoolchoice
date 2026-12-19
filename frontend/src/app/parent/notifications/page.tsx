'use client';

import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { NotificationsPanel } from '@/features/notifications/NotificationsPanel';

export default function ParentNotificationsPage() {
  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Notifications"
          subtitle="Payment receipts, admissions updates, announcements and messages."
        />
        <NotificationsPanel />
      </div>
    </ParentLayout>
  );
}
