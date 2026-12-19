'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Button, Card, CardContent, CardHeader, CardTitle, Input, Spinner, Textarea } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { settingsService } from '@/lib/api/settings';

export default function AdminSettingsPage() {
  const [form, setForm] = useState({ school_name: '', contact_email: '', contact_phone: '', address: '' });
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saved, setSaved] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const settings = await settingsService.school();
      setForm({
        school_name: settings.school_name ?? '',
        contact_email: settings.contact_email ?? '',
        contact_phone: settings.contact_phone ?? '',
        address: settings.address ?? '',
      });
    } catch (err) {
      setError(parseApiError(err, 'Could not load school settings.').message);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setError(null);
    setFieldErrors({});
    setSaved(false);
    try {
      const updated = await settingsService.updateSchool({
        school_name: form.school_name.trim(),
        contact_email: form.contact_email.trim() || null,
        contact_phone: form.contact_phone.trim() || null,
        address: form.address.trim() || null,
      });
      setForm({
        school_name: updated.school_name,
        contact_email: updated.contact_email ?? '',
        contact_phone: updated.contact_phone ?? '',
        address: updated.address ?? '',
      });
      setSaved(true);
    } catch (err) {
      const info = parseApiError(err, 'Could not save school settings.');
      setError(info.message);
      setFieldErrors(info.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6 max-w-2xl">
        <PageHeader
          title="Settings"
          subtitle="School profile shown across the admin and parent portals."
        />

        {loading ? (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading settings…
          </div>
        ) : (
          <Card>
            <CardHeader>
              <CardTitle>School Profile</CardTitle>
            </CardHeader>
            <CardContent>
              <form onSubmit={onSubmit} className="space-y-4">
                {error && <Alert variant="error">{error}</Alert>}
                {saved && (
                  <Alert variant="success">
                    Settings saved. The school name and contact details now appear in the portal headers.
                  </Alert>
                )}
                <Input
                  label="School name"
                  name="school_name"
                  value={form.school_name}
                  onChange={(e) => setForm({ ...form, school_name: e.target.value })}
                  error={fieldErrors.school_name}
                  required
                />
                <Input
                  label="Contact email"
                  name="contact_email"
                  type="email"
                  value={form.contact_email}
                  onChange={(e) => setForm({ ...form, contact_email: e.target.value })}
                  error={fieldErrors.contact_email}
                />
                <Input
                  label="Contact phone"
                  name="contact_phone"
                  type="tel"
                  value={form.contact_phone}
                  onChange={(e) => setForm({ ...form, contact_phone: e.target.value })}
                  error={fieldErrors.contact_phone}
                />
                <Textarea
                  label="Address"
                  name="address"
                  value={form.address}
                  onChange={(e) => setForm({ ...form, address: e.target.value })}
                  error={fieldErrors.address}
                  rows={3}
                />
                <Button type="submit" isLoading={saving}>
                  Save settings
                </Button>
              </form>
            </CardContent>
          </Card>
        )}
      </div>
    </AdminLayout>
  );
}
