'use client';

import { useCallback, useEffect, useState } from 'react';
import { TeacherLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Card,
  CardContent,
  EmptyState,
  Spinner,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { formatDateTime, type Announcement } from '@/lib/api/communications';
import { teacherService } from '@/lib/api/teacher';

function audienceLabel(a: Announcement): string {
  if (a.audience === 'teachers') return 'For teachers';
  if (a.audience === 'class') {
    return a.class_name ? `For ${a.class_name}` : 'For your class';
  }
  return 'School notice';
}

export default function TeacherAnnouncementsPage() {
  const [items, setItems] = useState<Announcement[] | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      setItems(await teacherService.announcements());
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(parseApiError(err, 'Could not load announcements.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <TeacherLayout>
      <div className="space-y-6">
        <PageHeader
          title="Announcements"
          subtitle="Notices for staff, the whole school and your classes."
        />
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        {items === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading announcements…</span>
          </div>
        ) : items !== null && items.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No announcements"
                description="School notices for you will appear here."
              />
            </CardContent>
          </Card>
        ) : items !== null ? (
          <div className="space-y-4">
            {items.map((item) => (
              <Card key={item.id}>
                <CardContent>
                  <div className="flex flex-wrap items-center gap-2">
                    <h2 className="text-lg font-semibold text-neutral-900">{item.title}</h2>
                    {item.is_pinned && <Badge variant="primary">Pinned</Badge>}
                    <Badge variant="neutral">{audienceLabel(item)}</Badge>
                  </div>
                  <p className="mt-1 text-sm text-neutral-500">
                    {formatDateTime(item.published_at ?? item.created_at)}
                    {item.publisher_name ? ` · ${item.publisher_name}` : ''}
                  </p>
                  <p className="mt-3 whitespace-pre-line text-neutral-700">{item.content}</p>
                </CardContent>
              </Card>
            ))}
          </div>
        ) : null}
      </div>
    </TeacherLayout>
  );
}
