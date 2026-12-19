'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { ParentLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Button, Card, CardContent, CardHeader, CardTitle, Input, Spinner, Textarea } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { PASSWORD_POLICY_HINT, validateNewPassword } from '@/lib/auth/password';
import { settingsService } from '@/lib/api/settings';
import { NotificationPreferencesPanel } from '@/features/notifications/NotificationPreferencesPanel';

export default function ParentSettingsPage() {
  const [email, setEmail] = useState('');
  const [form, setForm] = useState({ name: '', phone: '', address: '', occupation: '' });
  const [passwords, setPasswords] = useState({ current: '', next: '', confirm: '' });
  const [loading, setLoading] = useState(true);
  const [savingProfile, setSavingProfile] = useState(false);
  const [savingPassword, setSavingPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [profileSaved, setProfileSaved] = useState(false);
  const [passwordSaved, setPasswordSaved] = useState(false);
  const [profileFieldErrors, setProfileFieldErrors] = useState<Record<string, string>>({});
  const [passwordFieldErrors, setPasswordFieldErrors] = useState<Record<string, string>>({});
  const [passwordError, setPasswordError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const profile = await settingsService.profile();
      setEmail(profile.email);
      setForm({
        name: profile.name ?? '',
        phone: profile.phone ?? '',
        address: profile.address ?? '',
        occupation: profile.occupation ?? '',
      });
    } catch (err) {
      setError(parseApiError(err, 'Could not load your profile.').message);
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

  async function onSaveProfile(event: FormEvent) {
    event.preventDefault();
    setSavingProfile(true);
    setProfileSaved(false);
    setProfileFieldErrors({});
    try {
      const updated = await settingsService.updateProfile({
        name: form.name.trim(),
        phone: form.phone.trim() || null,
        address: form.address.trim() || null,
        occupation: form.occupation.trim() || null,
      });
      setForm({
        name: updated.name,
        phone: updated.phone ?? '',
        address: updated.address ?? '',
        occupation: updated.occupation ?? '',
      });
      setProfileSaved(true);
    } catch (err) {
      const info = parseApiError(err, 'Could not save your profile.');
      setProfileFieldErrors(info.fieldErrors);
      setError(info.message);
    } finally {
      setSavingProfile(false);
    }
  }

  async function onChangePassword(event: FormEvent) {
    event.preventDefault();
    const passwordError = validateNewPassword(passwords.next);
    if (passwordError) {
      setPasswordFieldErrors({ password: passwordError });
      return;
    }
    if (passwords.next !== passwords.confirm) {
      setPasswordFieldErrors({ password_confirmation: 'Passwords do not match.' });
      return;
    }
    setSavingPassword(true);
    setPasswordSaved(false);
    setPasswordError(null);
    setPasswordFieldErrors({});
    try {
      await settingsService.changePassword({
        current_password: passwords.current,
        password: passwords.next,
        password_confirmation: passwords.confirm,
      });
      setPasswords({ current: '', next: '', confirm: '' });
      setPasswordSaved(true);
    } catch (err) {
      const info = parseApiError(err, 'Could not change your password.');
      setPasswordError(info.message);
      setPasswordFieldErrors(info.fieldErrors);
    } finally {
      setSavingPassword(false);
    }
  }

  return (
    <ParentLayout>
      <div className="space-y-6 max-w-2xl">
        <PageHeader title="Account Settings" subtitle="Manage your profile and password." />

        {loading ? (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading your profile…
          </div>
        ) : (
          <>
            <Card>
              <CardHeader>
                <CardTitle>Profile Information</CardTitle>
              </CardHeader>
              <CardContent>
                <form onSubmit={onSaveProfile} className="space-y-4">
                  {error && <Alert variant="error">{error}</Alert>}
                  {profileSaved && <Alert variant="success">Profile saved.</Alert>}
                  <Input
                    label="Full name"
                    name="name"
                    value={form.name}
                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                    error={profileFieldErrors.name}
                    required
                  />
                  <Input label="Email" name="email" type="email" value={email} disabled helperText="Email is your login and cannot be changed here." />
                  <Input
                    label="Phone"
                    name="phone"
                    type="tel"
                    value={form.phone}
                    onChange={(e) => setForm({ ...form, phone: e.target.value })}
                    error={profileFieldErrors.phone}
                  />
                  <Input
                    label="Occupation"
                    name="occupation"
                    value={form.occupation}
                    onChange={(e) => setForm({ ...form, occupation: e.target.value })}
                    error={profileFieldErrors.occupation}
                  />
                  <Textarea
                    label="Address"
                    name="address"
                    value={form.address}
                    onChange={(e) => setForm({ ...form, address: e.target.value })}
                    error={profileFieldErrors.address}
                    rows={3}
                  />
                  <Button type="submit" isLoading={savingProfile}>
                    Save profile
                  </Button>
                </form>
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Change Password</CardTitle>
              </CardHeader>
              <CardContent>
                <form onSubmit={onChangePassword} className="space-y-4">
                  {passwordError && <Alert variant="error">{passwordError}</Alert>}
                  {passwordSaved && (
                    <Alert variant="success">
                      Password changed. Other devices have been signed out; this session stays signed in.
                    </Alert>
                  )}
                  <Input
                    label="Current password"
                    name="current_password"
                    type="password"
                    autoComplete="current-password"
                    value={passwords.current}
                    onChange={(e) => setPasswords({ ...passwords, current: e.target.value })}
                    error={passwordFieldErrors.current_password}
                    required
                  />
                  <Input
                    label="New password"
                    name="password"
                    type="password"
                    autoComplete="new-password"
                    value={passwords.next}
                    onChange={(e) => setPasswords({ ...passwords, next: e.target.value })}
                    error={passwordFieldErrors.password}
                    helperText={PASSWORD_POLICY_HINT}
                    required
                  />
                  <Input
                    label="Confirm new password"
                    name="password_confirmation"
                    type="password"
                    autoComplete="new-password"
                    value={passwords.confirm}
                    onChange={(e) => setPasswords({ ...passwords, confirm: e.target.value })}
                    error={passwordFieldErrors.password_confirmation}
                    required
                  />
                  <Button type="submit" isLoading={savingPassword}>
                    Change password
                  </Button>
                </form>
              </CardContent>
            </Card>
            <NotificationPreferencesPanel />
          </>
        )}
      </div>
    </ParentLayout>
  );
}
