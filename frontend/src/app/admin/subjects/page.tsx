'use client';

import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import {
  Alert,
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
  type Subject,
  type Teacher,
} from '@/lib/api/people';
import { ErrorState, LoadingState } from '@/features/payments/ui';

function classLabel(c: SchoolClass): string {
  return c.section ? `${c.name} ${c.section}` : c.name;
}

const emptyForm = { name: '', code: '', class_id: '', teacher_id: '' };

export default function AdminSubjectsPage() {
  const { toast } = useToast();
  const [subjects, setSubjects] = useState<Subject[] | null>(null);
  const [classes, setClasses] = useState<SchoolClass[]>([]);
  const [teachers, setTeachers] = useState<Teacher[]>([]);
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [actionError, setActionError] = useState('');
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');
  const [classFilter, setClassFilter] = useState('');
  const [form, setForm] = useState(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);

  const load = useCallback(async () => {
    setError('');
    try {
      const [subjectList, classList, teacherList] = await Promise.all([
        peopleService.listSubjects({
          search: appliedSearch || undefined,
          class_id: classFilter ? Number(classFilter) : undefined,
        }),
        peopleService.listClasses(),
        peopleService.listTeachers({ per_page: 100 }),
      ]);
      setSubjects(subjectList);
      setClasses(classList);
      setTeachers(teacherList.items);
    } catch (err) {
      setError(parseApiError(err, 'Could not load subjects.').message);
      setSubjects([]);
    }
  }, [appliedSearch, classFilter]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  async function run(
    action: () => Promise<void>,
    successMessage: string
  ): Promise<Record<string, string> | null> {
    setActionError('');
    try {
      await action();
      toast({ title: successMessage, variant: 'success' });
      await load();
      return null;
    } catch (err) {
      const parsed = parseApiError(err, 'Something went wrong.');
      if (Object.keys(parsed.fieldErrors).length > 0) return parsed.fieldErrors;
      setActionError(parsed.message);
      return null;
    }
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    const payload = {
      name: form.name.trim(),
      code: form.code.trim() || null,
      class_id: form.class_id ? Number(form.class_id) : null,
      teacher_id: form.teacher_id ? Number(form.teacher_id) : null,
    };
    setFieldErrors({});
    const errors = await run(async () => {
      if (editingId) {
        await peopleService.updateSubject(editingId, payload);
      } else {
        await peopleService.createSubject(payload);
      }
      setForm(emptyForm);
      setEditingId(null);
    }, editingId ? 'Subject updated.' : 'Subject created.');
    if (errors) setFieldErrors(errors);
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Subjects"
          subtitle="Subjects, their classes and teachers. A subject with results or a teacher assigned as primary subject cannot be deleted."
        />
        {actionError && <Alert variant="error">{actionError}</Alert>}

        <Card>
          <CardHeader>
            <CardTitle>{editingId ? 'Edit subject' : 'Add subject'}</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSubmit} className="grid gap-4 md:grid-cols-5">
              <Input
                label="Subject name"
                name="subject_name"
                error={fieldErrors.name}
                required
                value={form.name}
                onChange={(e) => setForm({ ...form, name: e.target.value })}
              />
              <Input
                label="Code"
                name="subject_code"
                error={fieldErrors.code}
                value={form.code}
                onChange={(e) => setForm({ ...form, code: e.target.value })}
              />
              <Select
                label="Class"
                name="subject_class"
                error={fieldErrors.class_id}
                value={form.class_id}
                placeholder="All classes"
                options={classes.map((c) => ({
                  value: String(c.id),
                  label: classLabel(c),
                }))}
                onChange={(e) => setForm({ ...form, class_id: e.target.value })}
              />
              <Select
                label="Teacher"
                name="subject_teacher"
                error={fieldErrors.teacher_id}
                value={form.teacher_id}
                placeholder="No teacher"
                options={teachers.map((t) => ({
                  value: String(t.id),
                  label: t.name ?? `Teacher #${t.id}`,
                }))}
                onChange={(e) =>
                  setForm({ ...form, teacher_id: e.target.value })
                }
              />
              <div className="flex items-end gap-2">
                <Button type="submit">
                  {editingId ? 'Save subject' : 'Add subject'}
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
                    Cancel
                  </Button>
                )}
              </div>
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
                label="Search name or code"
                name="subject_search"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
              <Select
                label="Class"
                name="subject_class_filter"
                value={classFilter}
                placeholder="All classes"
                options={classes.map((c) => ({
                  value: String(c.id),
                  label: classLabel(c),
                }))}
                onChange={(e) => setClassFilter(e.target.value)}
              />
              <div className="flex items-end">
                <Button type="submit" variant="outline">
                  Search
                </Button>
              </div>
            </form>

            {subjects === null ? (
              <LoadingState label="Loading subjects…" />
            ) : error ? (
              <ErrorState message={error} onRetry={() => void load()} />
            ) : subjects.length === 0 ? (
              <EmptyState
                title="No subjects found"
                description="Add a subject above, or clear the search/filter."
              />
            ) : (
              <div className="table-wrapper">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Subject</th>
                      <th>Code</th>
                      <th>Class</th>
                      <th>Teacher</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {subjects.map((s) => (
                      <tr key={s.id}>
                        <td>{s.name}</td>
                        <td>{s.code ?? '—'}</td>
                        <td>
                          {s.class ? classLabel(s.class) : 'All classes'}
                        </td>
                        <td>{s.teacher?.name ?? '—'}</td>
                        <td>
                          <div className="flex flex-wrap gap-2">
                            <Button
                              variant="outline"
                              size="sm"
                              onClick={() => {
                                setEditingId(s.id);
                                setForm({
                                  name: s.name,
                                  code: s.code ?? '',
                                  class_id: s.class_id
                                    ? String(s.class_id)
                                    : '',
                                  teacher_id: s.teacher_id
                                    ? String(s.teacher_id)
                                    : '',
                                });
                              }}
                            >
                              Edit
                            </Button>
                            {confirmDeleteId === s.id ? (
                              <>
                                <Button
                                  variant="danger"
                                  size="sm"
                                  onClick={() =>
                                    void run(async () => {
                                      await peopleService.deleteSubject(s.id);
                                      setConfirmDeleteId(null);
                                    }, 'Subject deleted.')
                                  }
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
                                onClick={() => setConfirmDeleteId(s.id)}
                              >
                                Delete
                              </Button>
                            )}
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
