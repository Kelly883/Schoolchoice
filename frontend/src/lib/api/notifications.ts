import { api } from './client';

export type NotificationCategory =
  | 'payments'
  | 'admissions'
  | 'announcements'
  | 'messages'
  | 'assignments';

export interface PortalNotification {
  id: number;
  type: string;
  category: NotificationCategory | null;
  title: string;
  body: string;
  action_url: string | null;
  read_at: string | null;
  created_at: string | null;
}

export interface NotificationPreference {
  category: NotificationCategory;
  email_enabled: boolean;
  in_app_enabled: boolean;
}

export const CATEGORY_LABELS: Record<NotificationCategory, string> = {
  payments: 'Payments & receipts',
  admissions: 'Admissions updates',
  announcements: 'School announcements',
  messages: 'Messages',
  assignments: 'Assignments & grades',
};

export const notificationsService = {
  async list(): Promise<{ items: PortalNotification[]; unreadCount: number }> {
    const { data } = await api.get('/notifications');
    return {
      items: Array.isArray(data.data) ? (data.data as PortalNotification[]) : [],
      unreadCount: Number(data.unread_count ?? 0),
    };
  },

  async unreadCount(): Promise<number> {
    const { data } = await api.get('/notifications/unread-count');
    return Number(data.data?.unread_count ?? 0);
  },

  async markRead(id: number): Promise<number> {
    const { data } = await api.post(`/notifications/${id}/read`);
    return Number(data.unread_count ?? 0);
  },

  async markAllRead(): Promise<void> {
    await api.post('/notifications/read-all');
  },

  async preferences(): Promise<NotificationPreference[]> {
    const { data } = await api.get('/notifications/preferences');
    return Array.isArray(data.data)
      ? (data.data as NotificationPreference[])
      : [];
  },

  async updatePreferences(
    preferences: NotificationPreference[]
  ): Promise<NotificationPreference[]> {
    const { data } = await api.put('/notifications/preferences', {
      preferences,
    });
    return Array.isArray(data.data)
      ? (data.data as NotificationPreference[])
      : preferences;
  },
};
