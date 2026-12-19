'use client';

import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { NotificationsPanel } from '@/features/notifications/NotificationsPanel';

export default function AdminNotificationsPage() {
  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Notifications"
          subtitle="Messages and updates addressed to you, with your delivery preferences."
        />
        <NotificationsPanel />
      </div>
    </AdminLayout>
  );
}
