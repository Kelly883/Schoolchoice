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
import {
  peopleService,
  type AcademicSession,
  type SchoolClass,
  type Subject,
  type Teacher,
  type Term,
} from '@/lib/api/people';
import { ErrorState, LoadingState } from '@/features/payments/ui';

function classLabel(c: SchoolClass): string {
  return c.section ? `${c.name} ${c.section}` : c.name;
}

export default function AdminClassesPage() {
  const [classes, setClasses] = useState<SchoolClass[] | null>(null);
  const [subjects, setSubjects] = useState<Subject[]>([]);
  const [teachers, setTeachers] = useState<Teacher[]>([]);
  const [sessions, setSessions] = useState<AcademicSession[]>([]);
  const [terms, setTerms] = useState<Term[]>([]);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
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

  async function run(action: () => Promise<void>, successMessage: string) {
    setActionError('');
    setNotice('');
    try {
      await action();
      setNotice(successMessage);
      await load();
    } catch (err) {
      setActionError(parseApiError(err, 'Something went wrong.').message);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Classes & structure"
          subtitle="Classes, subjects, academic sessions and terms."
        />
        {notice && <Alert variant="success">{notice}</Alert>}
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

type RunFn = (action: () => Promise<void>, successMessage: string) => Promise<void>;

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
    await run(async () => {
      if (editingId) {
        await peopleService.updateClass(editingId, payload);
      } else {
        await peopleService.createClass(payload);
      }
      setForm({ name: '', section: '', teacher_id: '', academic_session_id: '' });
      setEditingId(null);
    }, editingId ? 'Class updated.' : 'Class created.');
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
            required
            value={form.name}
            onChange={(e) => setForm({ ...form, name: e.target.value })}
          />
          <Input
            label="Section"
            name="class_section"
            value={form.section}
            onChange={(e) => setForm({ ...form, section: e.target.value })}
          />
          <Select
            label="Form teacher"
            name="class_teacher"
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

        {classes.length === 0 ? (
          <EmptyState title="No classes yet" description="Add the first class above." />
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
                {classes.map((c) => (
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

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    const payload = {
      name: form.name.trim(),
      code: form.code.trim() || null,
      class_id: form.class_id ? Number(form.class_id) : null,
      teacher_id: form.teacher_id ? Number(form.teacher_id) : null,
    };
    await run(async () => {
      if (editingId) {
        await peopleService.updateSubject(editingId, payload);
      } else {
        await peopleService.createSubject(payload);
      }
      setForm({ name: '', code: '', class_id: '', teacher_id: '' });
      setEditingId(null);
    }, editingId ? 'Subject updated.' : 'Subject created.');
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
            required
            value={form.name}
            onChange={(e) => setForm({ ...form, name: e.target.value })}
          />
          <Input
            label="Code"
            name="subject_code"
            value={form.code}
            onChange={(e) => setForm({ ...form, code: e.target.value })}
          />
          <Select
            label="Class"
            name="subject_class"
            value={form.class_id}
            placeholder="All classes"
            options={classes.map((c) => ({ value: String(c.id), label: classLabel(c) }))}
            onChange={(e) => setForm({ ...form, class_id: e.target.value })}
          />
          <Select
            label="Teacher"
            name="subject_teacher"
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

        {subjects.length === 0 ? (
          <EmptyState title="No subjects yet" description="Add the first subject above." />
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

  async function handleSessionSubmit(event: FormEvent) {
    event.preventDefault();
    await run(async () => {
      await peopleService.createSession({
        name: sessionForm.name.trim(),
        start_date: sessionForm.start_date,
        end_date: sessionForm.end_date,
        is_current: sessionForm.is_current,
      });
      setSessionForm({ name: '', start_date: '', end_date: '', is_current: false });
    }, 'Academic session created.');
  }

  async function handleTermSubmit(event: FormEvent) {
    event.preventDefault();
    await run(async () => {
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
            required
            value={sessionForm.name}
            onChange={(e) => setSessionForm({ ...sessionForm, name: e.target.value })}
          />
          <Input
            label="Start date"
            name="session_start"
            type="date"
            required
            value={sessionForm.start_date}
            onChange={(e) => setSessionForm({ ...sessionForm, start_date: e.target.value })}
          />
          <Input
            label="End date"
            name="session_end"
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
            required
            value={termForm.academic_session_id}
            placeholder="Select session"
            options={sessions.map((s) => ({ value: String(s.id), label: s.name }))}
            onChange={(e) => setTermForm({ ...termForm, academic_session_id: e.target.value })}
          />
          <Input
            label="Term name"
            name="term_name"
            required
            value={termForm.name}
            onChange={(e) => setTermForm({ ...termForm, name: e.target.value })}
          />
          <Input
            label="Start date"
            name="term_start"
            type="date"
            required
            value={termForm.start_date}
            onChange={(e) => setTermForm({ ...termForm, start_date: e.target.value })}
          />
          <Input
            label="End date"
            name="term_end"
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
