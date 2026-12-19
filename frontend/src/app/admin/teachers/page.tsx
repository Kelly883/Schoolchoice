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
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { peopleService, type Subject, type Teacher } from '@/lib/api/people';
import { ErrorState, LoadingState, Pagination } from '@/features/payments/ui';
import {
  AccountStatusAction,
  knownAccountStatus,
} from '@/features/admin/AccountStatusAction';
import { PASSWORD_POLICY_HINT, validateNewPassword } from '@/lib/auth/password';

const PAGE_SIZE = 20;
const STATUSES = ['active', 'inactive', 'on_leave'];

interface TeacherForm {
  name: string;
  email: string;
  password: string;
  phone: string;
  qualification: string;
  subject_id: string;
  employment_date: string;
  status: string;
}

const emptyForm: TeacherForm = {
  name: '',
  email: '',
  password: '',
  phone: '',
  qualification: '',
  subject_id: '',
  employment_date: '',
  status: 'active',
};

export default function AdminTeachersPage() {
  const [teachers, setTeachers] = useState<Teacher[] | null>(null);
  const [subjects, setSubjects] = useState<Subject[]>([]);
  const [error, setError] = useState('');
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  const [form, setForm] = useState<TeacherForm>(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState('');
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [deleteError, setDeleteError] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      const [list, subjectList] = await Promise.all([
        peopleService.listTeachers({
          search: appliedSearch || undefined,
          page,
          per_page: PAGE_SIZE,
        }),
        peopleService.listSubjects(),
      ]);
      setTeachers(list.items);
      setLastPage(list.lastPage);
      setTotal(list.total);
      setSubjects(subjectList);
    } catch (err) {
      setError(parseApiError(err, 'Could not load teachers.').message);
      setTeachers([]);
    }
  }, [appliedSearch, page]);

  useEffect(() => {
    const run = async () => { await load(); };
    void run();
  }, [load]);

  function startEdit(teacher: Teacher) {
    setEditingId(teacher.id);
    setFormError('');
    setFieldErrors({});
    setForm({
      name: teacher.name ?? '',
      email: teacher.email ?? '',
      password: '',
      phone: teacher.phone ?? '',
      qualification: teacher.qualification ?? '',
      subject_id: teacher.subject_id ? String(teacher.subject_id) : '',
      employment_date: teacher.employment_date ?? '',
      status: teacher.status,
    });
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    if (!editingId && form.password) {
      const passwordError = validateNewPassword(form.password);
      if (passwordError) {
        setFieldErrors({ password: passwordError });
        return;
      }
    }
    setSaving(true);
    setFormError('');
    setFieldErrors({});
    setNotice('');
    const payload = {
      name: form.name.trim(),
      email: form.email.trim(),
      phone: form.phone.trim() || null,
      qualification: form.qualification.trim() || null,
      subject_id: form.subject_id ? Number(form.subject_id) : null,
      employment_date: form.employment_date || null,
      status: form.status,
    };
    try {
      if (editingId) {
        await peopleService.updateTeacher(editingId, payload);
        setNotice('Teacher updated.');
      } else {
        await peopleService.createTeacher({
          ...payload,
          password: form.password || undefined,
        });
        setNotice(
          form.password
            ? 'Teacher created with the password you set.'
            : 'Teacher created. They must use “forgot password” before first login.'
        );
      }
      setForm(emptyForm);
      setEditingId(null);
      await load();
    } catch (err) {
      const info = parseApiError(err, 'Could not save the teacher.');
      setFormError(info.message);
      setFieldErrors(info.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    setDeleteError('');
    try {
      await peopleService.deleteTeacher(id);
      setConfirmDeleteId(null);
      setNotice('Teacher deleted.');
      await load();
    } catch (err) {
      setDeleteError(parseApiError(err, 'Could not delete the teacher.').message);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader title="Teachers" subtitle="Teaching staff records and subject assignment." />
        {notice && <Alert variant="success">{notice}</Alert>}
        {deleteError && <Alert variant="error">{deleteError}</Alert>}

        <Card>
          <CardHeader>
            <CardTitle>{editingId ? 'Edit teacher' : 'Add teacher'}</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSubmit} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-3">
                <Input
                  label="Full name"
                  name="name"
                  required
                  value={form.name}
                  error={fieldErrors.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                />
                <Input
                  label="Email"
                  name="email"
                  type="email"
                  required
                  value={form.email}
                  error={fieldErrors.email}
                  onChange={(e) => setForm({ ...form, email: e.target.value })}
                />
                {!editingId && (
                  <Input
                    label="Initial password (optional)"
                    name="password"
                    type="password"
                    value={form.password}
                    error={fieldErrors.password}
                    helperText={`Leave blank and the teacher resets it before first login. If set: ${PASSWORD_POLICY_HINT.toLowerCase()}`}
                    onChange={(e) => setForm({ ...form, password: e.target.value })}
                  />
                )}
                <Input
                  label="Phone"
                  name="phone"
                  value={form.phone}
                  error={fieldErrors.phone}
                  onChange={(e) => setForm({ ...form, phone: e.target.value })}
                />
                <Input
                  label="Qualification"
                  name="qualification"
                  value={form.qualification}
                  error={fieldErrors.qualification}
                  onChange={(e) => setForm({ ...form, qualification: e.target.value })}
                />
                <Select
                  label="Primary subject"
                  name="subject_id"
                  value={form.subject_id}
                  placeholder="No subject"
                  error={fieldErrors.subject_id}
                  options={subjects.map((s) => ({ value: String(s.id), label: s.name }))}
                  onChange={(e) => setForm({ ...form, subject_id: e.target.value })}
                />
                <Input
                  label="Employment date"
                  name="employment_date"
                  type="date"
                  value={form.employment_date}
                  error={fieldErrors.employment_date}
                  onChange={(e) => setForm({ ...form, employment_date: e.target.value })}
                />
                <Select
                  label="Status"
                  name="status"
                  value={form.status}
                  error={fieldErrors.status}
                  options={STATUSES.map((s) => ({ value: s, label: s }))}
                  onChange={(e) => setForm({ ...form, status: e.target.value })}
                />
              </div>
              <div className="flex gap-2">
                <Button type="submit" isLoading={saving}>
                  {editingId ? 'Save changes' : 'Add teacher'}
                </Button>
                {editingId && (
                  <Button
                    type="button"
                    variant="outline"
                    onClick={() => {
                      setEditingId(null);
                      setForm(emptyForm);
                    }}
                  >
                    Cancel edit
                  </Button>
                )}
              </div>
            </form>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Teacher records</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="mb-4 flex flex-wrap items-end gap-3">
              <div className="w-72">
                <Input
                  label="Search name or email"
                  name="search"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                      setPage(1);
                      setAppliedSearch(search.trim());
                    }
                  }}
                />
              </div>
              <Button
                variant="outline"
                onClick={() => {
                  setPage(1);
                  setAppliedSearch(search.trim());
                }}
              >
                Search
              </Button>
            </div>

            {teachers === null ? (
              <LoadingState label="Loading teachers…" />
            ) : error ? (
              <ErrorState message={error} onRetry={() => void load()} />
            ) : teachers.length === 0 ? (
              <EmptyState
                title="No teachers found"
                description="No teacher records match. Add a teacher above."
              />
            ) : (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Teacher</th>
                        <th>Email</th>
                        <th>Subject</th>
                        <th>Form classes</th>
                        <th>Status</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {teachers.map((teacher) => (
                        <tr key={teacher.id}>
                          <td>{teacher.name ?? `Teacher #${teacher.id}`}</td>
                          <td>{teacher.email ?? '—'}</td>
                          <td>{teacher.subject?.name ?? '—'}</td>
                          <td>
                            {teacher.classes && teacher.classes.length > 0
                              ? teacher.classes
                                  .map((c) => (c.section ? `${c.name} ${c.section}` : c.name))
                                  .join(', ')
                              : '—'}
                          </td>
                          <td>
                            <Badge variant={teacher.status === 'active' ? 'success' : 'neutral'}>
                              {teacher.status}
                            </Badge>
                          </td>
                          <td>
                            <div className="flex flex-wrap gap-2">
                              <Button variant="outline" size="sm" onClick={() => startEdit(teacher)}>
                                Edit
                              </Button>
                              {confirmDeleteId === teacher.id ? (
                                <>
                                  <Button
                                    variant="danger"
                                    size="sm"
                                    onClick={() => void handleDelete(teacher.id)}
                                  >
                                    Confirm delete
                                  </Button>
                                  <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => setConfirmDeleteId(null)}
                                  >
                                    Keep
                                  </Button>
                                </>
                              ) : (
                                <Button
                                  variant="ghost"
                                  size="sm"
                                  onClick={() => setConfirmDeleteId(teacher.id)}
                                >
                                  Delete
                                </Button>
                              )}
                              {teacher.user_id != null && (
                                <AccountStatusAction
                                  userId={teacher.user_id}
                                  knownStatus={knownAccountStatus(teacher)}
                                  accountLabel={
                                    teacher.name
                                      ? `${teacher.name}'s account`
                                      : "this teacher's account"
                                  }
                                  onNotice={(message) => {
                                    setDeleteError('');
                                    setNotice(message);
                                  }}
                                  onError={setDeleteError}
                                />
                              )}
                            </div>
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
    </AdminLayout>
  );
}
