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
  EmptyState,
  Input,
  Modal,
  Select,
  useToast,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  peopleService,
  type ParentDetail,
  type ParentProfile,
} from '@/lib/api/people';
import { ErrorState, LoadingState, Pagination } from '@/features/payments/ui';
import { AccountStatusAction } from '@/features/admin/AccountStatusAction';

const PAGE_SIZE = 20;

export default function AdminParentsPage() {
  const { toast } = useToast();
  const [parents, setParents] = useState<ParentProfile[] | null>(null);
  const [error, setError] = useState('');
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [actionError, setActionError] = useState('');

  const [detail, setDetail] = useState<ParentDetail | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [editForm, setEditForm] = useState({
    name: '',
    phone: '',
    address: '',
    occupation: '',
  });
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      const list = await peopleService.listParents({
        search: appliedSearch || undefined,
        status: statusFilter || undefined,
        page,
        per_page: PAGE_SIZE,
      });
      setParents(list.items);
      setLastPage(list.lastPage);
      setTotal(list.total);
    } catch (err) {
      setError(parseApiError(err, 'Could not load parents.').message);
      setParents([]);
    }
  }, [appliedSearch, statusFilter, page]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  function handleSearch(event: FormEvent) {
    event.preventDefault();
    setPage(1);
    setAppliedSearch(search.trim());
  }

  async function openDetail(parent: ParentProfile) {
    setDetailLoading(true);
    setFormError('');
    try {
      const loaded = await peopleService.getParent(parent.id);
      setDetail(loaded);
      setEditForm({
        name: loaded.name ?? '',
        phone: loaded.phone ?? '',
        address: loaded.address ?? '',
        occupation: loaded.occupation ?? '',
      });
    } catch (err) {
      setActionError(parseApiError(err, 'Could not load this parent.').message);
    } finally {
      setDetailLoading(false);
    }
  }

  async function handleSave(event: FormEvent) {
    event.preventDefault();
    if (!detail) return;
    setSaving(true);
    setFormError('');
    setFieldErrors({});
    try {
      const updated = await peopleService.updateParent(detail.id, {
        name: editForm.name.trim(),
        phone: editForm.phone.trim() || null,
        address: editForm.address.trim() || null,
        occupation: editForm.occupation.trim() || null,
      });
      setDetail(updated);
      toast({ title: 'Parent contact details updated.', variant: 'success' });
      await load();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not save.');
      setFormError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Parents"
          subtitle="Parent directory, linked students and account status."
        />
        {actionError && <Alert variant="error">{actionError}</Alert>}

        <Card>
          <CardContent className="space-y-4">
            <form onSubmit={handleSearch} className="grid gap-4 md:grid-cols-4">
              <Input
                label="Search name, email or phone"
                name="parent_search"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
              <Select
                label="Account status"
                name="parent_status"
                value={statusFilter}
                placeholder="All accounts"
                options={[
                  { value: 'active', label: 'Active' },
                  { value: 'disabled', label: 'Disabled' },
                ]}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setPage(1);
                }}
              />
              <div className="flex items-end">
                <Button type="submit" variant="outline">
                  Search
                </Button>
              </div>
            </form>

            {parents === null ? (
              <LoadingState label="Loading parents…" />
            ) : error ? (
              <ErrorState message={error} onRetry={() => void load()} />
            ) : parents.length === 0 ? (
              <EmptyState
                title="No parents found"
                description="No parent accounts match this search yet."
              />
            ) : (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Parent</th>
                        <th>Contact</th>
                        <th>Children</th>
                        <th>Account</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {parents.map((parent) => (
                        <tr key={parent.id}>
                          <td>
                            <div className="font-medium">
                              {parent.name ?? '—'}
                            </div>
                            <div className="text-sm text-neutral-500">
                              {parent.email ?? '—'}
                              {!parent.email_verified && ' · email unverified'}
                            </div>
                          </td>
                          <td>
                            <div>{parent.phone ?? '—'}</div>
                            {parent.occupation && (
                              <div className="text-sm text-neutral-500">
                                {parent.occupation}
                              </div>
                            )}
                          </td>
                          <td>{parent.children_count ?? '—'}</td>
                          <td>
                            {parent.user_status === 'disabled' ? (
                              <Badge variant="error">Disabled</Badge>
                            ) : (
                              <Badge variant="success">Active</Badge>
                            )}
                          </td>
                          <td>
                            <Button
                              variant="outline"
                              size="sm"
                              disabled={detailLoading}
                              onClick={() => void openDetail(parent)}
                            >
                              View
                            </Button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <Pagination
                  currentPage={page}
                  lastPage={lastPage}
                  total={total}
                  onPageChange={setPage}
                />
              </>
            )}
          </CardContent>
        </Card>
      </div>

      <Modal
        isOpen={detail !== null}
        onClose={() => setDetail(null)}
        title={detail?.name ?? 'Parent'}
        size="lg"
      >
        {detail && (
          <div className="space-y-6">
            <div className="space-y-1 text-sm text-neutral-600">
              <p>{detail.email}</p>
              <p>
                Account:{' '}
                {detail.user_status === 'disabled' ? 'Disabled' : 'Active'}
                {detail.email_verified
                  ? ' · email verified'
                  : ' · email not verified'}
              </p>
            </div>

            <div>
              <h3 className="font-semibold text-neutral-900 mb-2">
                Linked students ({detail.children.length})
              </h3>
              {detail.children.length === 0 ? (
                <p className="text-sm text-neutral-500">
                  No students are linked to this parent yet.
                </p>
              ) : (
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Student</th>
                        <th>Admission no.</th>
                        <th>Class</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {detail.children.map((child) => (
                        <tr key={child.id}>
                          <td>{child.name}</td>
                          <td>{child.admission_number}</td>
                          <td>
                            {child.class
                              ? `${child.class.name}${child.class.section ? ` ${child.class.section}` : ''}`
                              : '—'}
                          </td>
                          <td>
                            <Badge
                              variant={
                                child.status === 'active'
                                  ? 'success'
                                  : 'neutral'
                              }
                            >
                              {child.status}
                            </Badge>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>

            <form onSubmit={handleSave} className="space-y-4">
              <h3 className="font-semibold text-neutral-900">
                Contact details
              </h3>
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-2">
                <Input
                  label="Full name"
                  name="parent_name"
                  error={fieldErrors.name}
                  required
                  value={editForm.name}
                  onChange={(e) =>
                    setEditForm({ ...editForm, name: e.target.value })
                  }
                />
                <Input
                  label="Phone"
                  name="parent_phone"
                  error={fieldErrors.phone}
                  value={editForm.phone}
                  onChange={(e) =>
                    setEditForm({ ...editForm, phone: e.target.value })
                  }
                />
                <Input
                  label="Address"
                  name="parent_address"
                  error={fieldErrors.address}
                  value={editForm.address}
                  onChange={(e) =>
                    setEditForm({ ...editForm, address: e.target.value })
                  }
                />
                <Input
                  label="Occupation"
                  name="parent_occupation"
                  error={fieldErrors.occupation}
                  value={editForm.occupation}
                  onChange={(e) =>
                    setEditForm({ ...editForm, occupation: e.target.value })
                  }
                />
              </div>
              <Button type="submit" isLoading={saving} disabled={saving}>
                Save details
              </Button>
            </form>

            <div className="border-t border-neutral-200 pt-4">
              <h3 className="font-semibold text-neutral-900 mb-2">
                Account access
              </h3>
              <AccountStatusAction
                userId={detail.user_id}
                knownStatus={detail.user_status}
                accountLabel="this parent's account"
                onNotice={(message) => {
                  toast({ title: message, variant: 'success' });
                  setDetail({
                    ...detail,
                    user_status: message.startsWith('Account disabled')
                      ? 'disabled'
                      : 'active',
                  });
                  void load();
                }}
                onError={setActionError}
              />
            </div>
          </div>
        )}
      </Modal>
    </AdminLayout>
  );
}
