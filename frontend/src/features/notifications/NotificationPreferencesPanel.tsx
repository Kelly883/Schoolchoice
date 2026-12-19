'use client';

import { useCallback, useEffect, useState } from 'react';
import { Alert, Card, CardContent, CardHeader, CardTitle, Spinner } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  CATEGORY_LABELS,
  notificationsService,
  type NotificationPreference,
} from '@/lib/api/notifications';

/**
 * Per-category email / in-app toggles. Each toggle saves immediately;
 * a failed save reverts and shows the error.
 */
export function NotificationPreferencesPanel() {
  const [prefs, setPrefs] = useState<NotificationPreference[] | null>(null);
  const [error, setError] = useState('');
  const [savingCategory, setSavingCategory] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      setPrefs(await notificationsService.preferences());
      setError('');
    } catch (err) {
      setError(parseApiError(err, 'Could not load notification preferences.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function toggle(
    category: NotificationPreference['category'],
    field: 'email_enabled' | 'in_app_enabled',
    value: boolean
  ) {
    if (!prefs) return;
    const previous = prefs;
    const next = prefs.map((row) =>
      row.category === category ? { ...row, [field]: value } : row
    );
    setPrefs(next);
    setSavingCategory(category);
    setError('');
    try {
      setPrefs(await notificationsService.updatePreferences(next));
    } catch (err) {
      setPrefs(previous);
      setError(parseApiError(err, 'Could not save notification preferences.').message);
    } finally {
      setSavingCategory(null);
    }
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle>Notification Preferences</CardTitle>
      </CardHeader>
      <CardContent>
        {error && (
          <div className="mb-4">
            <Alert variant="error">{error}</Alert>
          </div>
        )}
        {prefs === null && !error ? (
          <div className="flex items-center gap-3 py-4">
            <Spinner /> <span>Loading preferences…</span>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-neutral-500">
                  <th className="py-2 pr-4 font-medium">Category</th>
                  <th className="py-2 pr-4 font-medium">Email</th>
                  <th className="py-2 font-medium">In-app</th>
                </tr>
              </thead>
              <tbody>
                {(prefs ?? []).map((row) => (
                  <tr key={row.category} className="border-t border-neutral-100">
                    <td className="py-3 pr-4 font-medium text-neutral-800">
                      {CATEGORY_LABELS[row.category] ?? row.category}
                    </td>
                    <td className="py-3 pr-4">
                      <input
                        type="checkbox"
                        aria-label={`Email for ${CATEGORY_LABELS[row.category] ?? row.category}`}
                        checked={row.email_enabled}
                        disabled={savingCategory === row.category}
                        onChange={(e) =>
                          void toggle(row.category, 'email_enabled', e.target.checked)
                        }
                      />
                    </td>
                    <td className="py-3">
                      <input
                        type="checkbox"
                        aria-label={`In-app for ${CATEGORY_LABELS[row.category] ?? row.category}`}
                        checked={row.in_app_enabled}
                        disabled={savingCategory === row.category}
                        onChange={(e) =>
                          void toggle(row.category, 'in_app_enabled', e.target.checked)
                        }
                      />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            <p className="mt-3 text-xs text-neutral-500">
              Changes save immediately and apply to new notifications.
            </p>
          </div>
        )}
      </CardContent>
    </Card>
  );
}
