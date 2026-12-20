'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  EmptyState,
  Input,
  Select,
  useToast,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  peopleService,
  type Officer,
  type OfficerRole,
} from '@/lib/api/people';
import { ErrorState, LoadingState } from '@/features/payments/ui';
import { AccountStatusAction } from '@/features/admin/AccountStatusAction';

const ROLE_OPTIONS = [
  { value: 'admissions_officer', label: 'Admissions officer' },
  { value: 'finance_officer', label: 'Finance officer' },
];

function roleLabel(role: string): string {
  return role === 'admissions_officer'
    ? 'Admissions officer'
    : role === 'finance_officer'
      ? 'Finance officer'
      : role;
}

export default function AdminOfficersPage() {
  const { toast } = useToast();
  const [officers, setOfficers] = useState<Officer[] | null>(null);
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [actionError, setActionError] = useState('');
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [roleFilter, setRoleFilter] = useState('');
  const [form, setForm] = useState({
    name: '',
    email: '',
    role: 'admissions_officer' as OfficerRole,
  });
  const [creating, setCreating] = useState(false);
  const [formError, setFormError] = useState('');
  const [busyId, setBusyId] = useState<number | null>(null);

  const load = useCallback(async () => {
    setError('');
    try {
      setOfficers(
        await peopleService.listOfficers({
          search: appliedSearch || undefined,
          role: roleFilter || undefined,
        })
      );
    } catch (err) {
      setError(parseApiError(err, 'Could not load officers.').message);
      setOfficers([]);
    }
  }, [appliedSearch, roleFilter]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function handleCreate(event: FormEvent) {
    event.preventDefault();
    setCreating(true);
    setFormError('');
    setFieldErrors({});
    try {
      const officer = await peopleService.createOfficer({
        name: form.name.trim(),
        email: form.email.trim(),
        role: form.role,
      });
      toast({ title: `${officer.name} (${roleLabel(officer.role)}) created. Verification and password-set links were emailed to ${officer.email}; the password link expires in 60 minutes, after which they can use “Forgot password”.`, variant: 'success' });
      setForm({ name: '', email: '', role: 'admissions_officer' });
      await load();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not create the officer.');
      setFormError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setCreating(false);
    }
  }

  async function changeRole(officer: Officer, role: OfficerRole) {
    if (role === officer.role) return;
    setBusyId(officer.id);
    setActionError('');
    try {
      await peopleService.updateOfficer(officer.id, { role });
      toast({ title: `${officer.name} is now a ${roleLabel(role).toLowerCase()}.`, variant: 'success' });
      await load();
    } catch (err) {
      setActionError(parseApiError(err, 'Could not change the role.').message);
    } finally {
      setBusyId(null);
    }
  }

  async function resendSetup(officer: Officer) {
    setBusyId(officer.id);
    setActionError('');
    try {
      await peopleService.resendOfficerSetup(officer.id);
      toast({ title: `Setup links re-sent to ${officer.email}. The password-set link expires in 60 minutes.`, variant: 'success' });
    } catch (err) {
      setActionError(
        parseApiError(err, 'Could not re-send setup links.').message
      );
    } finally {
      setBusyId(null);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Officers"
          subtitle="Admissions and finance officer accounts. New officers activate through emailed verification and password-set links — no password is ever shown here."
        />
        {actionError && <Alert variant="error">{actionError}</Alert>}

        <Card>
          <CardHeader>
            <CardTitle>Create officer account</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleCreate} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-4">
                <Input
                  label="Full name"
                  name="officer_name"
                  error={fieldErrors.name}
                  required
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                />
                <Input
                  label="Email"
                  name="officer_email"
                  error={fieldErrors.email}
                  type="email"
                  required
                  value={form.email}
                  onChange={(e) => setForm({ ...form, email: e.target.value })}
                />
                <Select
                  label="Role"
                  name="officer_role"
                  error={fieldErrors.role}
                  value={form.role}
                  options={ROLE_OPTIONS}
                  onChange={(e) =>
                    setForm({ ...form, role: e.target.value as OfficerRole })
                  }
                />
                <div className="flex items-end">
                  <Button type="submit" isLoading={creating} disabled={creating}>
                    Create &amp; email setup links
                  </Button>
                </div>
              </div>
              <p className="text-sm text-neutral-500">
                Admissions officers get Admissions, Documents and the
                enrollment/admissions reports. Finance officers get Fees,
                Payments, Refunds and the fees report.
              </p>
            </form>
          </CardContent>
        </Card>

        <Card>
          <CardContent className="space-y-4">
            <form
              onSubmit={(event) => {
                event.preventDefault();
                setAppliedSearch(search.trim());
              }}
              className="grid gap-4 md:grid-cols-4"
            >
              <Input
                label="Search name or email"
                name="officer_search"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
              <Select
                label="Role"
                name="officer_role_filter"
                value={roleFilter}
                placeholder="All officers"
                options={ROLE_OPTIONS}
                onChange={(e) => setRoleFilter(e.target.value)}
              />
              <div className="flex items-end">
                <Button type="submit" variant="outline">
                  Search
                </Button>
              </div>
            </form>

            {officers === null ? (
              <LoadingState label="Loading officers…" />
            ) : error ? (
              <ErrorState message={error} onRetry={() => void load()} />
            ) : officers.length === 0 ? (
              <EmptyState
                title="No officer accounts"
                description="Create the first admissions or finance officer above."
              />
            ) : (
              <div className="table-wrapper">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Officer</th>
                      <th>Role</th>
                      <th>Account</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {officers.map((officer) => (
                      <tr key={officer.id}>
                        <td>
                          <div className="font-medium">{officer.name}</div>
                          <div className="text-sm text-neutral-500">
                            {officer.email}
                            {!officer.email_verified &&
                              ' · setup not completed'}
                          </div>
                        </td>
                        <td>
                          <Select
                            label=""
                            name={`officer-role-${officer.id}`}
                            aria-label={`Role for ${officer.name}`}
                            value={officer.role}
                            options={ROLE_OPTIONS}
                            disabled={busyId === officer.id}
                            onChange={(e) =>
                              void changeRole(
                                officer,
                                e.target.value as OfficerRole
                              )
                            }
                          />
                        </td>
                        <td>
                          {officer.status === 'disabled' ? (
                            <Badge variant="error">Disabled</Badge>
                          ) : officer.email_verified ? (
                            <Badge variant="success">Active</Badge>
                          ) : (
                            <Badge variant="warning">Pending setup</Badge>
                          )}
                        </td>
                        <td>
                          <div className="flex flex-wrap items-center gap-2">
                            <Button
                              variant="outline"
                              size="sm"
                              disabled={
                                busyId === officer.id ||
                                officer.status === 'disabled'
                              }
                              isLoading={busyId === officer.id}
                              onClick={() => void resendSetup(officer)}
                            >
                              Re-send setup links
                            </Button>
                            <AccountStatusAction
                              userId={officer.id}
                              knownStatus={officer.status}
                              accountLabel="this officer's account"
                              onNotice={(message) => {
                                toast({ title: message, variant: 'success' });
                                void load();
                              }}
                              onError={setActionError}
                            />
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
