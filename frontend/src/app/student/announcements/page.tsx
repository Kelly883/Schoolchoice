'use client';

import { useCallback, useEffect, useState } from 'react';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Card,
  CardContent,
  EmptyState,
  Spinner,
} from '@/components/ui';
import {
  formatDateTime,
  type Announcement,
} from '@/lib/api/communications';
import { parseApiError } from '@/lib/api/errors';
import { studentService } from '@/lib/api/student';

function audienceLabel(a: Announcement): string {
  if (a.audience === 'class') {
    return a.class_name ? `For ${a.class_name}` : 'For your class';
  }
  return 'School notice';
}

export default function StudentAnnouncementsPage() {
  const [items, setItems] = useState<Announcement[] | null>(null);
  const [loadError, setLoadError] = useState('');

  const load = useCallback(async () => {
    try {
      setItems(await studentService.announcements());
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(
        parseApiError(err, 'Could not load announcements.').message
      );
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Announcements"
        subtitle="Notices from the school for you and your class."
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
      ) : (
        <div className="space-y-4">
          {(items ?? []).map((a) => (
            <Card key={a.id}>
              <CardContent>
                <div className="flex flex-wrap items-center gap-2">
                  <h2 className="text-lg font-medium">{a.title}</h2>
                  {a.is_pinned && <Badge variant="primary">Pinned</Badge>}
                  <Badge>{audienceLabel(a)}</Badge>
                </div>
                <p className="mt-2 whitespace-pre-wrap text-sm text-neutral-700">
                  {a.content}
                </p>
                <p className="mt-2 text-xs text-neutral-500">
                  {a.published_at ? formatDateTime(a.published_at) : ''}
                  {a.publisher_name ? ` · ${a.publisher_name}` : ''}
                </p>
              </CardContent>
            </Card>
          ))}
        </div>
      )}
    </div>
  );
}
