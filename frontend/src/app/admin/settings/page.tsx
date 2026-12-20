'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Button, Card, CardContent, CardHeader, CardTitle, Input, Spinner, Textarea, useToast } from '@/components/ui';
import { isFormDirty, useUnsavedChanges } from '@/lib/hooks/useUnsavedChanges';
import { parseApiError } from '@/lib/api/errors';
import { settingsService } from '@/lib/api/settings';

export default function AdminSettingsPage() {
  const { toast } = useToast();
  const [form, setForm] = useState({
    school_name: '',
    contact_email: '',
    contact_phone: '',
    address: '',
    application_fee_enabled: false,
    application_fee_amount: '',
    assignments_enabled: true,
    logo_url: '',
    brand_primary_color: '',
    brand_secondary_color: '',
    admission_letter_body: '',
    whatsapp_number: '',
    map_latitude: '',
    map_longitude: '',
    storage_quota_mb_per_user: '200',
    storage_quota_mb_school: '5120',
  });
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saved, setSaved] = useState(false);
  // Snapshot of the last loaded/saved form: the unsaved-changes guard
  // (incl. the admission-letter body on this page) compares against it.
  const [baseline, setBaseline] = useState<typeof form | null>(null);
  useUnsavedChanges(
    !loading && baseline !== null && isFormDirty(form, baseline),
    'You have unsaved settings changes. Leave this page and lose them?'
  );

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const settings = await settingsService.school();
      const loadedForm = {
        school_name: settings.school_name ?? '',
        contact_email: settings.contact_email ?? '',
        contact_phone: settings.contact_phone ?? '',
        address: settings.address ?? '',
        application_fee_enabled: settings.application_fee_enabled ?? false,
        application_fee_amount: settings.application_fee_amount ?? '',
        assignments_enabled: settings.assignments_enabled ?? true,
        logo_url: settings.logo_url ?? '',
        brand_primary_color: settings.brand_primary_color ?? '',
        brand_secondary_color: settings.brand_secondary_color ?? '',
        admission_letter_body: settings.admission_letter_body ?? '',
        whatsapp_number: settings.whatsapp_number ?? '',
        map_latitude:
          settings.map_latitude != null ? String(settings.map_latitude) : '',
        map_longitude:
          settings.map_longitude != null ? String(settings.map_longitude) : '',
        storage_quota_mb_per_user: String(settings.storage_quota_mb_per_user ?? 200),
        storage_quota_mb_school: String(settings.storage_quota_mb_school ?? 5120),
      };
      setForm(loadedForm);
      setBaseline(loadedForm);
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
        application_fee_enabled: form.application_fee_enabled,
        application_fee_amount: Number(form.application_fee_amount) || 0,
        assignments_enabled: form.assignments_enabled,
        logo_url: form.logo_url.trim() || null,
        brand_primary_color: form.brand_primary_color.trim() || null,
        brand_secondary_color: form.brand_secondary_color.trim() || null,
        admission_letter_body: form.admission_letter_body.trim() || null,
        whatsapp_number: form.whatsapp_number.trim() || null,
        map_latitude: form.map_latitude.trim()
          ? Number(form.map_latitude)
          : null,
        map_longitude: form.map_longitude.trim()
          ? Number(form.map_longitude)
          : null,
        storage_quota_mb_per_user: Number(form.storage_quota_mb_per_user) || 0,
        storage_quota_mb_school: Number(form.storage_quota_mb_school) || 0,
      });
      const savedForm = {
        school_name: updated.school_name,
        contact_email: updated.contact_email ?? '',
        contact_phone: updated.contact_phone ?? '',
        address: updated.address ?? '',
        application_fee_enabled: updated.application_fee_enabled ?? false,
        application_fee_amount: updated.application_fee_amount ?? '',
        assignments_enabled: updated.assignments_enabled ?? true,
        logo_url: updated.logo_url ?? '',
        brand_primary_color: updated.brand_primary_color ?? '',
        brand_secondary_color: updated.brand_secondary_color ?? '',
        admission_letter_body: updated.admission_letter_body ?? '',
        whatsapp_number: updated.whatsapp_number ?? '',
        map_latitude:
          updated.map_latitude != null ? String(updated.map_latitude) : '',
        map_longitude:
          updated.map_longitude != null ? String(updated.map_longitude) : '',
        storage_quota_mb_per_user: String(updated.storage_quota_mb_per_user ?? 200),
        storage_quota_mb_school: String(updated.storage_quota_mb_school ?? 5120),
      };
      setForm(savedForm);
      setBaseline(savedForm);
      setSaved(true);
      toast({
        title: 'Settings saved',
        description:
          'The school name and contact details now appear in the portal headers.',
        variant: 'success',
      });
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
                <fieldset className="space-y-4 border-t border-neutral-200 pt-4">
                  <legend className="text-sm font-semibold text-neutral-900">
                    Public website
                  </legend>
                  <Input
                    label="WhatsApp number (international format)"
                    name="whatsapp_number"
                    type="tel"
                    value={form.whatsapp_number}
                    onChange={(e) =>
                      setForm({ ...form, whatsapp_number: e.target.value })
                    }
                    error={fieldErrors.whatsapp_number}
                    placeholder="+2348012345678"
                  />
                  <p className="text-xs text-neutral-500">
                    Shows a WhatsApp chat button on the public website.
                    Leave blank to hide it.
                  </p>
                  <div className="grid gap-4 sm:grid-cols-2">
                    <Input
                      label="Map latitude (optional)"
                      name="map_latitude"
                      type="number"
                      step="any"
                      min="-90"
                      max="90"
                      value={form.map_latitude}
                      onChange={(e) =>
                        setForm({ ...form, map_latitude: e.target.value })
                      }
                      error={fieldErrors.map_latitude}
                      placeholder="6.5244000"
                    />
                    <Input
                      label="Map longitude (optional)"
                      name="map_longitude"
                      type="number"
                      step="any"
                      min="-180"
                      max="180"
                      value={form.map_longitude}
                      onChange={(e) =>
                        setForm({ ...form, map_longitude: e.target.value })
                      }
                      error={fieldErrors.map_longitude}
                      placeholder="3.3792000"
                    />
                  </div>
                  <p className="text-xs text-neutral-500">
                    Precise pin for the contact-page map. Enter both or
                    leave both blank to map the address above instead.
                  </p>
                </fieldset>
                <fieldset className="space-y-4 border-t border-neutral-200 pt-4">
                  <legend className="text-sm font-semibold text-neutral-900">
                    Admissions
                  </legend>
                  <label className="flex items-center gap-2 text-sm text-neutral-700">
                    <input
                      type="checkbox"
                      checked={form.application_fee_enabled}
                      onChange={(e) =>
                        setForm({ ...form, application_fee_enabled: e.target.checked })
                      }
                    />
                    Charge an application fee (payable after submission, before review)
                  </label>
                  <Input
                    label="Application fee amount (NGN)"
                    name="application_fee_amount"
                    type="number"
                    min="0"
                    step="0.01"
                    value={form.application_fee_amount}
                    onChange={(e) => setForm({ ...form, application_fee_amount: e.target.value })}
                    error={fieldErrors.application_fee_amount}
                  />
                  <p className="text-xs text-neutral-500">
                    Zero or disabled means no fee. Changing the amount never
                    reprices applications already submitted.
                  </p>
                </fieldset>
                <fieldset className="space-y-4 border-t border-neutral-200 pt-4">
                  <legend className="text-sm font-semibold text-neutral-900">
                    Assignments
                  </legend>
                  <label className="flex items-center gap-2 text-sm text-neutral-700">
                    <input
                      type="checkbox"
                      checked={form.assignments_enabled}
                      onChange={(e) =>
                        setForm({ ...form, assignments_enabled: e.target.checked })
                      }
                    />
                    Enable assignments for teachers, students and parents
                  </label>
                  <p className="text-xs text-neutral-500">
                    When off, assignment entry points are hidden in the
                    teacher, student and parent portals. Existing
                    assignments and submissions are kept.
                  </p>
                </fieldset>
                <fieldset className="space-y-4 border-t border-neutral-200 pt-4">
                  <legend className="text-sm font-semibold text-neutral-900">
                    Admission letter branding
                  </legend>
                  <Input
                    label="Logo URL"
                    name="logo_url"
                    value={form.logo_url}
                    onChange={(e) => setForm({ ...form, logo_url: e.target.value })}
                    error={fieldErrors.logo_url}
                    placeholder="https://… or /logo.png"
                  />
                  <div className="grid gap-4 sm:grid-cols-2">
                    <Input
                      label="Primary colour"
                      name="brand_primary_color"
                      value={form.brand_primary_color}
                      onChange={(e) => setForm({ ...form, brand_primary_color: e.target.value })}
                      error={fieldErrors.brand_primary_color}
                      placeholder="#1d4ed8"
                    />
                    <Input
                      label="Secondary colour"
                      name="brand_secondary_color"
                      value={form.brand_secondary_color}
                      onChange={(e) => setForm({ ...form, brand_secondary_color: e.target.value })}
                      error={fieldErrors.brand_secondary_color}
                      placeholder="#0f172a"
                    />
                  </div>
                  <Textarea
                    label="Admission letter body (optional)"
                    name="admission_letter_body"
                    value={form.admission_letter_body}
                    onChange={(e) => setForm({ ...form, admission_letter_body: e.target.value })}
                    error={fieldErrors.admission_letter_body}
                    rows={4}
                    placeholder="Leave blank for the default offer wording."
                  />
                </fieldset>
                                <fieldset className="space-y-4 border-t border-neutral-200 pt-4">
                  <legend className="text-sm font-semibold text-neutral-900">
                    Upload storage quotas
                  </legend>
                  <div className="grid gap-4 sm:grid-cols-2">
                    <Input
                      label="Per-user quota (MB, 0 = unlimited)"
                      name="storage_quota_mb_per_user"
                      type="number"
                      min="0"
                      value={form.storage_quota_mb_per_user}
                      onChange={(e) =>
                        setForm({ ...form, storage_quota_mb_per_user: e.target.value })
                      }
                      error={fieldErrors.storage_quota_mb_per_user}
                    />
                    <Input
                      label="Whole-school quota (MB, 0 = unlimited)"
                      name="storage_quota_mb_school"
                      type="number"
                      min="0"
                      value={form.storage_quota_mb_school}
                      onChange={(e) =>
                        setForm({ ...form, storage_quota_mb_school: e.target.value })
                      }
                      error={fieldErrors.storage_quota_mb_school}
                    />
                  </div>
                  <p className="text-xs text-neutral-500">
                    Applies to document, application-document and assignment
                    uploads. Uploads that would exceed a quota are refused
                    with an explanation.
                  </p>
                </fieldset>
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
