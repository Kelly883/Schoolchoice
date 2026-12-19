'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import {
  Alert,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Spinner,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  CATEGORY_LABELS,
  notificationsService,
  type PortalNotification,
} from '@/lib/api/notifications';
import { formatDateTime } from '@/lib/api/communications';
import { NotificationPreferencesPanel } from './NotificationPreferencesPanel';

/**
 * In-app notification list with unread state, mark-read actions and
 * the preferences panel. Shared by the parent and admin portals.
 */
export function NotificationsPanel() {
  const [items, setItems] = useState<PortalNotification[] | null>(null);
  const [unreadCount, setUnreadCount] = useState(0);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    try {
      const result = await notificationsService.list();
      setItems(result.items);
      setUnreadCount(result.unreadCount);
      setError('');
    } catch (err) {
      setItems(null);
      setError(parseApiError(err, 'Could not load notifications.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function markRead(id: number) {
    try {
      const remaining = await notificationsService.markRead(id);
      setUnreadCount(remaining);
      setItems((current) =>
        (current ?? []).map((item) =>
          item.id === id
            ? { ...item, read_at: item.read_at ?? new Date().toISOString() }
            : item
        )
      );
    } catch (err) {
      setError(parseApiError(err, 'Could not mark the notification as read.').message);
    }
  }

  async function markAllRead() {
    try {
      await notificationsService.markAllRead();
      setUnreadCount(0);
      setItems((current) =>
        (current ?? []).map((item) => ({
          ...item,
          read_at: item.read_at ?? new Date().toISOString(),
        }))
      );
    } catch (err) {
      setError(parseApiError(err, 'Could not mark notifications as read.').message);
    }
  }

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <CardTitle>
              Notifications
              {unreadCount > 0 && (
                <span className="ml-2 rounded-full bg-primary-600 px-2 py-0.5 text-xs font-semibold text-white">
                  {unreadCount} unread
                </span>
              )}
            </CardTitle>
            {unreadCount > 0 && (
              <Button size="sm" variant="outline" onClick={() => void markAllRead()}>
                Mark all read
              </Button>
            )}
          </div>
        </CardHeader>
        <CardContent>
          {error && (
            <div className="mb-4">
              <Alert variant="error">
                {error}{' '}
                <button type="button" className="underline" onClick={() => void load()}>
                  Retry
                </button>
              </Alert>
            </div>
          )}
          {items === null && !error ? (
            <div className="flex items-center gap-3 py-6">
              <Spinner /> <span>Loading notifications…</span>
            </div>
          ) : items !== null && items.length === 0 ? (
            <EmptyState
              title="No notifications yet"
              description="Payment receipts, admissions updates, announcements and messages will appear here."
            />
          ) : (
            <ul className="divide-y divide-neutral-100">
              {(items ?? []).map((item) => (
                <li
                  key={item.id}
                  className={`py-4 ${item.read_at ? '' : 'bg-primary-50/50 -mx-2 px-2 rounded'}`}
                >
                  <div className="flex flex-wrap items-baseline gap-2">
                    <span
                      className={`font-medium ${item.read_at ? 'text-neutral-700' : 'text-neutral-900'}`}
                    >
                      {item.title}
                    </span>
                    {item.category && (
                      <span className="text-xs font-semibold uppercase tracking-wide text-primary-600">
                        {CATEGORY_LABELS[item.category] ?? item.category}
                      </span>
                    )}
                    {item.created_at && (
                      <span className="text-xs text-neutral-500">
                        {formatDateTime(item.created_at)}
                      </span>
                    )}
                  </div>
                  <p className="mt-1 whitespace-pre-line text-sm text-neutral-600">
                    {item.body}
                  </p>
                  <div className="mt-2 flex gap-3 text-sm">
                    {item.action_url && (
                      <Link
                        href={item.action_url}
                        className="font-medium text-primary-600 hover:underline"
                        onClick={() => {
                          if (!item.read_at) void markRead(item.id);
                        }}
                      >
                        View
                      </Link>
                    )}
                    {!item.read_at && (
                      <button
                        type="button"
                        className="font-medium text-neutral-600 hover:underline"
                        onClick={() => void markRead(item.id)}
                      >
                        Mark read
                      </button>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </CardContent>
      </Card>

      <NotificationPreferencesPanel />
    </div>
  );
}
