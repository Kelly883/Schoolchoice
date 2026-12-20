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
  type SchoolClass,
  type Student,
} from '@/lib/api/people';
import { ErrorState, LoadingState, Pagination } from '@/features/payments/ui';
import {
  AccountStatusAction,
  knownAccountStatus,
} from '@/features/admin/AccountStatusAction';
import { StudentImportPanel } from '@/features/admin-wave2/panels';

const PAGE_SIZE = 20;
const STATUSES = ['active', 'inactive', 'suspended', 'graduated', 'withdrawn'];

interface StudentForm {
  admission_number: string;
  first_name: string;
  last_name: string;
  date_of_birth: string;
  gender: string;
  class_id: string;
  parent_id: string;
  admission_date: string;
  status: string;
}

const emptyForm: StudentForm = {
  admission_number: '',
  first_name: '',
  last_name: '',
  date_of_birth: '',
  gender: 'female',
  class_id: '',
  parent_id: '',
  admission_date: '',
  status: 'active',
};

export default function AdminStudentsPage() {
  const { toast } = useToast();
  const [students, setStudents] = useState<Student[] | null>(null);
  const [classes, setClasses] = useState<SchoolClass[]>([]);
  const [error, setError] = useState('');
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [classFilter, setClassFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  const [form, setForm] = useState<StudentForm>(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [loginEmailByStudent, setLoginEmailByStudent] = useState<Record<number, string>>({});
  const [loginBusyId, setLoginBusyId] = useState<number | null>(null);
  const [deleteError, setDeleteError] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      const [list, classList] = await Promise.all([
        peopleService.listStudents({
          search: appliedSearch || undefined,
          class_id: classFilter ? Number(classFilter) : undefined,
          status: statusFilter || undefined,
          page,
          per_page: PAGE_SIZE,
        }),
        peopleService.listClasses(),
      ]);
      setStudents(list.items);
      setLastPage(list.lastPage);
      setTotal(list.total);
      setClasses(classList);
    } catch (err) {
      setError(parseApiError(err, 'Could not load students.').message);
      setStudents([]);
    }
  }, [appliedSearch, classFilter, statusFilter, page]);

  useEffect(() => {
    const run = async () => { await load(); };
    void run();
  }, [load]);

  function startEdit(student: Student) {
    setEditingId(student.id);
    setFormError('');
    setFieldErrors({});
    setForm({
      admission_number: student.admission_number,
      first_name: student.first_name,
      last_name: student.last_name,
      date_of_birth: student.date_of_birth ?? '',
      gender: student.gender,
      class_id: student.class_id ? String(student.class_id) : '',
      parent_id: student.parent_id ? String(student.parent_id) : '',
      admission_date: student.admission_date ?? '',
      status: student.status,
    });
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setFormError('');
    setFieldErrors({});
    const payload = {
      admission_number: form.admission_number.trim() || null,
      first_name: form.first_name.trim(),
      last_name: form.last_name.trim(),
      date_of_birth: form.date_of_birth,
      gender: form.gender,
      class_id: form.class_id ? Number(form.class_id) : null,
      parent_id: form.parent_id ? Number(form.parent_id) : null,
      admission_date: form.admission_date || null,
      status: form.status,
    };
    try {
      if (editingId) {
        await peopleService.updateStudent(editingId, payload);
        toast({ title: 'Student updated.', variant: 'success' });
      } else {
        await peopleService.createStudent(payload);
        toast({ title: 'Student created.', variant: 'success' });
      }
      setForm(emptyForm);
      setEditingId(null);
      await load();
    } catch (err) {
      const info = parseApiError(err, 'Could not save the student.');
      setFormError(info.message);
      setFieldErrors(info.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function handleProvisionLogin(student: Student) {
    const email = (loginEmailByStudent[student.id] ?? '').trim();
    if (!email) {
      setDeleteError(`Enter an email to create/link ${student.name}'s student login.`);
      return;
    }
    setLoginBusyId(student.id);
    setDeleteError('');
    try {
      const result = await peopleService.provisionStudentAccount(student.id, email);
      toast({ title: result.created
          ? `Student login created for ${student.name}; setup emails sent to ${email}.`
          : `Student login linked for ${student.name} (${email}).`, variant: 'success' });
      await load();
    } catch (err) {
      setDeleteError(parseApiError(err, 'Could not link the student login.').message);
    } finally {
      setLoginBusyId(null);
    }
  }

  async function handleUnlinkLogin(student: Student) {
    setLoginBusyId(student.id);
    setDeleteError('');
    try {
      await peopleService.unlinkStudentAccount(student.id);
      toast({ title: `Student login unlinked for ${student.name}.`, variant: 'success' });
      await load();
    } catch (err) {
      setDeleteError(parseApiError(err, 'Could not unlink the student login.').message);
    } finally {
      setLoginBusyId(null);
    }
  }

  async function handleDelete(id: number) {
    setDeleteError('');
    try {
      await peopleService.deleteStudent(id);
      setConfirmDeleteId(null);
      toast({ title: 'Student deleted.', variant: 'success' });
      await load();
    } catch (err) {
      setDeleteError(parseApiError(err, 'Could not delete the student.').message);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader title="Students" subtitle="Student records, class placement and parent links." />
        {deleteError && <Alert variant="error">{deleteError}</Alert>}

        <StudentImportPanel onDone={() => void load()} />

        <Card>
          <CardHeader>
            <CardTitle>{editingId ? 'Edit student' : 'Add student'}</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSubmit} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-3">
                <Input
                  label="First name"
                  name="first_name"
                  required
                  value={form.first_name}
                  error={fieldErrors.first_name}
                  onChange={(e) => setForm({ ...form, first_name: e.target.value })}
                />
                <Input
                  label="Last name"
                  name="last_name"
                  required
                  value={form.last_name}
                  error={fieldErrors.last_name}
                  onChange={(e) => setForm({ ...form, last_name: e.target.value })}
                />
                <Input
                  label="Admission number (blank = auto)"
                  name="admission_number"
                  value={form.admission_number}
                  error={fieldErrors.admission_number}
                  onChange={(e) => setForm({ ...form, admission_number: e.target.value })}
                />
                <Input
                  label="Date of birth"
                  name="date_of_birth"
                  type="date"
                  required
                  value={form.date_of_birth}
                  error={fieldErrors.date_of_birth}
                  onChange={(e) => setForm({ ...form, date_of_birth: e.target.value })}
                />
                <Select
                  label="Gender"
                  name="gender"
                  value={form.gender}
                  error={fieldErrors.gender}
                  options={[
                    { value: 'female', label: 'Female' },
                    { value: 'male', label: 'Male' },
                  ]}
                  onChange={(e) => setForm({ ...form, gender: e.target.value })}
                />
                <Select
                  label="Class"
                  name="class_id"
                  value={form.class_id}
                  placeholder="No class"
                  error={fieldErrors.class_id}
                  options={classes.map((c) => ({
                    value: String(c.id),
                    label: c.section ? `${c.name} ${c.section}` : c.name,
                  }))}
                  onChange={(e) => setForm({ ...form, class_id: e.target.value })}
                />
                <Input
                  label="Parent record ID (optional)"
                  name="parent_id"
                  type="number"
                  min="1"
                  value={form.parent_id}
                  error={fieldErrors.parent_id}
                  helperText="Links the student to a parent account record."
                  onChange={(e) => setForm({ ...form, parent_id: e.target.value })}
                />
                <Input
                  label="Admission date"
                  name="admission_date"
                  type="date"
                  value={form.admission_date}
                  error={fieldErrors.admission_date}
                  onChange={(e) => setForm({ ...form, admission_date: e.target.value })}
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
                  {editingId ? 'Save changes' : 'Add student'}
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
            <CardTitle>Student records</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="mb-4 grid gap-3 md:grid-cols-4">
              <Input
                label="Search name or admission no."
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
              <Select
                label="Class"
                name="class_filter"
                value={classFilter}
                placeholder="All classes"
                options={classes.map((c) => ({
                  value: String(c.id),
                  label: c.section ? `${c.name} ${c.section}` : c.name,
                }))}
                onChange={(e) => {
                  setPage(1);
                  setClassFilter(e.target.value);
                }}
              />
              <Select
                label="Status"
                name="status_filter"
                value={statusFilter}
                placeholder="All statuses"
                options={STATUSES.map((s) => ({ value: s, label: s }))}
                onChange={(e) => {
                  setPage(1);
                  setStatusFilter(e.target.value);
                }}
              />
              <div className="flex items-end">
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
            </div>

            {students === null ? (
              <LoadingState label="Loading students…" />
            ) : error ? (
              <ErrorState message={error} onRetry={() => void load()} />
            ) : students.length === 0 ? (
              <EmptyState
                title="No students found"
                description="No student records match. Add a student above or clear the filters."
              />
            ) : (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Student</th>
                        <th>Admission no.</th>
                        <th>Class</th>
                        <th>Parent</th>
                        <th>Student login</th>
                        <th>Status</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {students.map((student) => (
                        <tr key={student.id}>
                          <td>{student.name}</td>
                          <td>{student.admission_number}</td>
                          <td>
                            {student.class
                              ? student.class.section
                                ? `${student.class.name} ${student.class.section}`
                                : student.class.name
                              : '—'}
                          </td>
                          <td>
                            {student.parent
                              ? student.parent.name || `Parent #${student.parent.id}`
                              : '—'}
                          </td>
                          <td>
                            {student.user ? (
                              <div className="space-y-1">
                                <div>{student.user.email}</div>
                                <Button
                                  variant="ghost"
                                  size="sm"
                                  disabled={loginBusyId === student.id}
                                  onClick={() => void handleUnlinkLogin(student)}
                                >
                                  Unlink login
                                </Button>
                              </div>
                            ) : (
                              <div className="flex min-w-52 gap-2">
                                <Input
                                  label={`Login email for ${student.name}`}
                                  name={`student-login-${student.id}`}
                                  type="email"
                                  placeholder="student@example.com"
                                  value={loginEmailByStudent[student.id] ?? ''}
                                  onChange={(e) =>
                                    setLoginEmailByStudent({
                                      ...loginEmailByStudent,
                                      [student.id]: e.target.value,
                                    })
                                  }
                                />
                                <Button
                                  variant="outline"
                                  size="sm"
                                  disabled={loginBusyId === student.id}
                                  isLoading={loginBusyId === student.id}
                                  onClick={() => void handleProvisionLogin(student)}
                                >
                                  Link login
                                </Button>
                              </div>
                            )}
                          </td>
                          <td>
                            <Badge variant={student.status === 'active' ? 'success' : 'neutral'}>
                              {student.status}
                            </Badge>
                          </td>
                          <td>
                            <div className="flex flex-wrap gap-2">
                              <Button variant="outline" size="sm" onClick={() => startEdit(student)}>
                                Edit
                              </Button>
                              {confirmDeleteId === student.id ? (
                                <>
                                  <Button
                                    variant="danger"
                                    size="sm"
                                    onClick={() => void handleDelete(student.id)}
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
                                  onClick={() => setConfirmDeleteId(student.id)}
                                >
                                  Delete
                                </Button>
                              )}
                              {/* Parent-account disable/enable, shown when
                                  the payload carries the parent's user id
                                  (parent.user_id; parent.id is the profile
                                  id, never a user id). */}
                              {student.parent?.user_id != null && (
                                <AccountStatusAction
                                  userId={student.parent.user_id as number}
                                  knownStatus={knownAccountStatus(
                                    student.parent ?? student
                                  )}
                                  accountLabel="the parent account"
                                  onNotice={(message) => {
                                    setDeleteError('');
                                    toast({ title: message, variant: 'success' });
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
