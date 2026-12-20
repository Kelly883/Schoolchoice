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
  SearchBar,
  Select,
  useToast,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  peopleService,
  type AcademicSession,
  type SchoolClass,
  type Subject,
  type Teacher,
  type Term,
} from '@/lib/api/people';
import { ErrorState, LoadingState } from '@/features/payments/ui';
import { PromotionPanel } from '@/features/admin-wave2/panels';

function classLabel(c: SchoolClass): string {
  return c.section ? `${c.name} ${c.section}` : c.name;
}

export default function AdminClassesPage() {
  const { toast } = useToast();
  const [classes, setClasses] = useState<SchoolClass[] | null>(null);
  const [subjects, setSubjects] = useState<Subject[]>([]);
  const [teachers, setTeachers] = useState<Teacher[]>([]);
  const [sessions, setSessions] = useState<AcademicSession[]>([]);
  const [terms, setTerms] = useState<Term[]>([]);
  const [error, setError] = useState('');
  const [actionError, setActionError] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      const [classList, subjectList, teacherList, sessionList, termList] =
        await Promise.all([
          peopleService.listClasses(),
          peopleService.listSubjects(),
          peopleService.listTeachers({ per_page: 100 }),
          peopleService.listSessions(),
          peopleService.listTerms(),
        ]);
      setClasses(classList);
      setSubjects(subjectList);
      setTeachers(teacherList.items);
      setSessions(sessionList);
      setTerms(termList);
    } catch (err) {
      setError(parseApiError(err, 'Could not load classes.').message);
      setClasses([]);
    }
  }, []);

  useEffect(() => {
    const run = async () => { await load(); };
    void run();
  }, [load]);

  /**
   * Runs a mutation, toasts success and reloads. Returns per-field
   * 422 errors (when the API sent them) so the calling form can show
   * them inline; other failures surface as the page action error.
   */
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
      if (Object.keys(parsed.fieldErrors).length > 0) {
        return parsed.fieldErrors;
      }
      setActionError(parsed.message);
      return null;
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Classes & structure"
          subtitle="Classes, subjects, academic sessions and terms."
        />
        {actionError && <Alert variant="error">{actionError}</Alert>}

        {classes === null ? (
          <Card>
            <CardContent>
              <LoadingState label="Loading structure…" />
            </CardContent>
          </Card>
        ) : error ? (
          <Card>
            <CardContent>
              <ErrorState message={error} onRetry={() => void load()} />
            </CardContent>
          </Card>
        ) : (
          <>
            <ClassesSection
              classes={classes}
              teachers={teachers}
              sessions={sessions}
              run={run}
            />
            <PromotionPanel classes={classes} onDone={() => void load()} />
            <SubjectsSection
              subjects={subjects}
              classes={classes}
              teachers={teachers}
              run={run}
            />
            <SessionsTermsSection sessions={sessions} terms={terms} run={run} />
          </>
        )}
      </div>
    </AdminLayout>
  );
}

type RunFn = (
  action: () => Promise<void>,
  successMessage: string
) => Promise<Record<string, string> | null>;

// ---------------------------------------------------------------------------

function ClassesSection({
  classes,
  teachers,
  sessions,
  run,
}: {
  classes: SchoolClass[];
  teachers: Teacher[];
  sessions: AcademicSession[];
  run: RunFn;
}) {
  const [form, setForm] = useState({ name: '', section: '', teacher_id: '', academic_session_id: '' });
  const [editingId, setEditingId] = useState<number | null>(null);
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [search, setSearch] = useState('');
  const visibleClasses = classes.filter((c) => {
    const term = search.trim().toLowerCase();
    if (!term) return true;
    return [classLabel(c), c.teacher?.name ?? '', c.academic_session?.name ?? '']
      .join(' ')
      .toLowerCase()
      .includes(term);
  });

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    const payload = {
      name: form.name.trim(),
      section: form.section.trim() || null,
      teacher_id: form.teacher_id ? Number(form.teacher_id) : null,
      academic_session_id: form.academic_session_id
        ? Number(form.academic_session_id)
        : null,
    };
    setFieldErrors({});
    const errors = await run(async () => {
      if (editingId) {
        await peopleService.updateClass(editingId, payload);
      } else {
        await peopleService.createClass(payload);
      }
      setForm({ name: '', section: '', teacher_id: '', academic_session_id: '' });
      setEditingId(null);
    }, editingId ? 'Class updated.' : 'Class created.');
    if (errors) setFieldErrors(errors);
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle>Classes</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        <form onSubmit={handleSubmit} className="grid gap-4 md:grid-cols-5">
          <Input
            label="Class name"
            name="class_name"
            error={fieldErrors.name}
            required
            value={form.name}
            onChange={(e) => setForm({ ...form, name: e.target.value })}
          />
          <Input
            label="Section"
            name="class_section"
            error={fieldErrors.section}
            value={form.section}
            onChange={(e) => setForm({ ...form, section: e.target.value })}
          />
          <Select
            label="Form teacher"
            name="class_teacher"
            error={fieldErrors.teacher_id}
            value={form.teacher_id}
            placeholder="No form teacher"
            options={teachers.map((t) => ({
              value: String(t.id),
              label: t.name ?? `Teacher #${t.id}`,
            }))}
            onChange={(e) => setForm({ ...form, teacher_id: e.target.value })}
          />
          <Select
            label="Academic session"
            name="class_session"
            error={fieldErrors.academic_session_id}
            value={form.academic_session_id}
            placeholder="No session"
            options={sessions.map((s) => ({ value: String(s.id), label: s.name }))}
            onChange={(e) => setForm({ ...form, academic_session_id: e.target.value })}
          />
          <div className="flex items-end gap-2">
            <Button type="submit">{editingId ? 'Save class' : 'Add class'}</Button>
            {editingId && (
              <Button
                type="button"
                variant="outline"
                onClick={() => {
                  setEditingId(null);
                  setForm({ name: '', section: '', teacher_id: '', academic_session_id: '' });
                }}
              >
                Cancel
              </Button>
            )}
          </div>
        </form>

        <SearchBar
          value={search}
          onSearch={setSearch}
          placeholder="Search classes by name, teacher or session"
          label="Search classes"
        />
        {visibleClasses.length === 0 ? (
          <EmptyState
            title={search ? 'No classes match your search' : 'No classes yet'}
            description={search ? 'Try a different search.' : 'Add the first class above.'}
          />
        ) : (
          <div className="table-wrapper">
            <table className="table">
              <thead>
                <tr>
                  <th>Class</th>
                  <th>Form teacher</th>
                  <th>Session</th>
                  <th>Students</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                {visibleClasses.map((c) => (
                  <tr key={c.id}>
                    <td>{classLabel(c)}</td>
                    <td>{c.teacher?.name ?? '—'}</td>
                    <td>{c.academic_session?.name ?? '—'}</td>
                    <td>{c.students_count ?? 0}</td>
                    <td>
                      <div className="flex flex-wrap gap-2">
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => {
                            setEditingId(c.id);
                            setForm({
                              name: c.name,
                              section: c.section ?? '',
                              teacher_id: c.teacher_id ? String(c.teacher_id) : '',
                              academic_session_id: c.academic_session_id
                                ? String(c.academic_session_id)
                                : '',
                            });
                          }}
                        >
                          Edit
                        </Button>
                        {confirmDeleteId === c.id ? (
                          <>
                            <Button
                              variant="danger"
                              size="sm"
                              onClick={() =>
                                void run(async () => {
                                  await peopleService.deleteClass(c.id);
                                  setConfirmDeleteId(null);
                                }, 'Class deleted.')
                              }
                            >
                              Confirm delete
                            </Button>
                            <Button variant="ghost" size="sm" onClick={() => setConfirmDeleteId(null)}>
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button variant="ghost" size="sm" onClick={() => setConfirmDeleteId(c.id)}>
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
  );
}

// ---------------------------------------------------------------------------

function SubjectsSection({
  subjects,
  classes,
  teachers,
  run,
}: {
  subjects: Subject[];
  classes: SchoolClass[];
  teachers: Teacher[];
  run: RunFn;
}) {
  const [form, setForm] = useState({ name: '', code: '', class_id: '', teacher_id: '' });
  const [editingId, setEditingId] = useState<number | null>(null);
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [search, setSearch] = useState('');
  const visibleSubjects = subjects.filter((subject) => {
    const term = search.trim().toLowerCase();
    if (!term) return true;
    return [
      subject.name,
      subject.code ?? '',
      subject.class ? classLabel(subject.class) : '',
      subject.teacher?.name ?? '',
    ]
      .join(' ')
      .toLowerCase()
      .includes(term);
  });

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
      setForm({ name: '', code: '', class_id: '', teacher_id: '' });
      setEditingId(null);
    }, editingId ? 'Subject updated.' : 'Subject created.');
    if (errors) setFieldErrors(errors);
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle>Subjects</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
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
            options={classes.map((c) => ({ value: String(c.id), label: classLabel(c) }))}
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
            onChange={(e) => setForm({ ...form, teacher_id: e.target.value })}
          />
          <div className="flex items-end gap-2">
            <Button type="submit">{editingId ? 'Save subject' : 'Add subject'}</Button>
            {editingId && (
              <Button
                type="button"
                variant="outline"
                onClick={() => {
                  setEditingId(null);
                  setForm({ name: '', code: '', class_id: '', teacher_id: '' });
                }}
              >
                Cancel
              </Button>
            )}
          </div>
        </form>

        <SearchBar
          value={search}
          onSearch={setSearch}
          placeholder="Search subjects by name, code, class or teacher"
          label="Search subjects"
        />
        {visibleSubjects.length === 0 ? (
          <EmptyState
            title={search ? 'No subjects match your search' : 'No subjects yet'}
            description={search ? 'Try a different search.' : 'Add the first subject above.'}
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
                {visibleSubjects.map((s) => (
                  <tr key={s.id}>
                    <td>{s.name}</td>
                    <td>{s.code ?? '—'}</td>
                    <td>{s.class ? classLabel(s.class) : 'All classes'}</td>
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
                              class_id: s.class_id ? String(s.class_id) : '',
                              teacher_id: s.teacher_id ? String(s.teacher_id) : '',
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
                            <Button variant="ghost" size="sm" onClick={() => setConfirmDeleteId(null)}>
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button variant="ghost" size="sm" onClick={() => setConfirmDeleteId(s.id)}>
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
  );
}

// ---------------------------------------------------------------------------

function SessionsTermsSection({
  sessions,
  terms,
  run,
}: {
  sessions: AcademicSession[];
  terms: Term[];
  run: RunFn;
}) {
  const [sessionForm, setSessionForm] = useState({
    name: '',
    start_date: '',
    end_date: '',
    is_current: false,
  });
  const [termForm, setTermForm] = useState({
    academic_session_id: '',
    name: '',
    start_date: '',
    end_date: '',
    is_current: false,
  });
  const [confirmDelete, setConfirmDelete] = useState<string | null>(null);
  const [sessionFieldErrors, setSessionFieldErrors] = useState<Record<string, string>>({});
  const [termFieldErrors, setTermFieldErrors] = useState<Record<string, string>>({});

  async function handleSessionSubmit(event: FormEvent) {
    event.preventDefault();
    setSessionFieldErrors({});
    const errors = await run(async () => {
      await peopleService.createSession({
        name: sessionForm.name.trim(),
        start_date: sessionForm.start_date,
        end_date: sessionForm.end_date,
        is_current: sessionForm.is_current,
      });
      setSessionForm({ name: '', start_date: '', end_date: '', is_current: false });
    }, 'Academic session created.');
    if (errors) setSessionFieldErrors(errors);
  }

  async function handleTermSubmit(event: FormEvent) {
    event.preventDefault();
    setTermFieldErrors({});
    const errors = await run(async () => {
      await peopleService.createTerm({
        academic_session_id: Number(termForm.academic_session_id),
        name: termForm.name.trim(),
        start_date: termForm.start_date,
        end_date: termForm.end_date,
        is_current: termForm.is_current,
      });
      setTermForm({
        academic_session_id: '',
        name: '',
        start_date: '',
        end_date: '',
        is_current: false,
      });
    }, 'Term created.');
    if (errors) setTermFieldErrors(errors);
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle>Academic sessions &amp; terms</CardTitle>
      </CardHeader>
      <CardContent className="space-y-6">
        <p className="text-sm text-neutral-600">
          Exactly one session and one term can be current. Setting a new current
          session or term automatically unsets the previous one.
        </p>

        <form onSubmit={handleSessionSubmit} className="grid gap-4 md:grid-cols-5">
          <Input
            label="Session name (e.g. 2026/2027)"
            name="session_name"
            error={sessionFieldErrors.name}
            required
            value={sessionForm.name}
            onChange={(e) => setSessionForm({ ...sessionForm, name: e.target.value })}
          />
          <Input
            label="Start date"
            name="session_start"
            error={sessionFieldErrors.start_date}
            type="date"
            required
            value={sessionForm.start_date}
            onChange={(e) => setSessionForm({ ...sessionForm, start_date: e.target.value })}
          />
          <Input
            label="End date"
            name="session_end"
            error={sessionFieldErrors.end_date}
            type="date"
            required
            value={sessionForm.end_date}
            onChange={(e) => setSessionForm({ ...sessionForm, end_date: e.target.value })}
          />
          <label className="flex items-end gap-2 pb-2 text-sm">
            <input
              type="checkbox"
              checked={sessionForm.is_current}
              onChange={(e) => setSessionForm({ ...sessionForm, is_current: e.target.checked })}
            />
            Make current
          </label>
          <div className="flex items-end">
            <Button type="submit">Add session</Button>
          </div>
        </form>

        {sessions.length === 0 ? (
          <EmptyState title="No academic sessions" description="Add a session above." />
        ) : (
          <div className="table-wrapper">
            <table className="table">
              <thead>
                <tr>
                  <th>Session</th>
                  <th>Dates</th>
                  <th>Current</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                {sessions.map((s) => (
                  <tr key={s.id}>
                    <td>{s.name}</td>
                    <td>
                      {s.start_date} → {s.end_date}
                    </td>
                    <td>{s.is_current ? <Badge variant="success">Current</Badge> : '—'}</td>
                    <td>
                      <div className="flex flex-wrap gap-2">
                        {!s.is_current && (
                          <Button
                            variant="outline"
                            size="sm"
                            onClick={() =>
                              void run(
                                async () => {
                                  await peopleService.setCurrentSession(s.id);
                                },
                                `${s.name} is now the current session.`
                              )
                            }
                          >
                            Set current
                          </Button>
                        )}
                        {confirmDelete === `session-${s.id}` ? (
                          <>
                            <Button
                              variant="danger"
                              size="sm"
                              onClick={() =>
                                void run(async () => {
                                  await peopleService.deleteSession(s.id);
                                  setConfirmDelete(null);
                                }, 'Session deleted.')
                              }
                            >
                              Confirm delete
                            </Button>
                            <Button variant="ghost" size="sm" onClick={() => setConfirmDelete(null)}>
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setConfirmDelete(`session-${s.id}`)}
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

        <form onSubmit={handleTermSubmit} className="grid gap-4 md:grid-cols-6">
          <Select
            label="Session"
            name="term_session"
            error={termFieldErrors.academic_session_id}
            required
            value={termForm.academic_session_id}
            placeholder="Select session"
            options={sessions.map((s) => ({ value: String(s.id), label: s.name }))}
            onChange={(e) => setTermForm({ ...termForm, academic_session_id: e.target.value })}
          />
          <Input
            label="Term name"
            name="term_name"
            error={termFieldErrors.name}
            required
            value={termForm.name}
            onChange={(e) => setTermForm({ ...termForm, name: e.target.value })}
          />
          <Input
            label="Start date"
            name="term_start"
            error={termFieldErrors.start_date}
            type="date"
            required
            value={termForm.start_date}
            onChange={(e) => setTermForm({ ...termForm, start_date: e.target.value })}
          />
          <Input
            label="End date"
            name="term_end"
            error={termFieldErrors.end_date}
            type="date"
            required
            value={termForm.end_date}
            onChange={(e) => setTermForm({ ...termForm, end_date: e.target.value })}
          />
          <label className="flex items-end gap-2 pb-2 text-sm">
            <input
              type="checkbox"
              checked={termForm.is_current}
              onChange={(e) => setTermForm({ ...termForm, is_current: e.target.checked })}
            />
            Make current
          </label>
          <div className="flex items-end">
            <Button type="submit">Add term</Button>
          </div>
        </form>

        {terms.length === 0 ? (
          <EmptyState title="No terms" description="Add a term above." />
        ) : (
          <div className="table-wrapper">
            <table className="table">
              <thead>
                <tr>
                  <th>Term</th>
                  <th>Session</th>
                  <th>Dates</th>
                  <th>Current</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                {terms.map((t) => (
                  <tr key={t.id}>
                    <td>{t.name}</td>
                    <td>
                      {sessions.find((s) => s.id === t.academic_session_id)?.name ?? '—'}
                    </td>
                    <td>
                      {t.start_date} → {t.end_date}
                    </td>
                    <td>{t.is_current ? <Badge variant="success">Current</Badge> : '—'}</td>
                    <td>
                      <div className="flex flex-wrap gap-2">
                        {!t.is_current && (
                          <Button
                            variant="outline"
                            size="sm"
                            onClick={() =>
                              void run(
                                async () => {
                                  await peopleService.setCurrentTerm(t.id);
                                },
                                `${t.name} is now the current term.`
                              )
                            }
                          >
                            Set current
                          </Button>
                        )}
                        {confirmDelete === `term-${t.id}` ? (
                          <>
                            <Button
                              variant="danger"
                              size="sm"
                              onClick={() =>
                                void run(async () => {
                                  await peopleService.deleteTerm(t.id);
                                  setConfirmDelete(null);
                                }, 'Term deleted.')
                              }
                            >
                              Confirm delete
                            </Button>
                            <Button variant="ghost" size="sm" onClick={() => setConfirmDelete(null)}>
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setConfirmDelete(`term-${t.id}`)}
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
  );
}
