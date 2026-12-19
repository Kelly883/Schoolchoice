'use client';

import {
  useCallback,
  useEffect,
  useMemo,
  useRef,
  useState,
  type FormEvent,
} from 'react';
import Link from 'next/link';
import { TeacherLayout } from '@/components/layout';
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
  Spinner,
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { teacherService, type TeacherClass } from '@/lib/api/teacher';
import {
  assignmentsService,
  formatScore,
  type Assignment,
} from '@/lib/api/assignments';
import {
  AssignmentStatusBadge,
  DownloadButton,
  DueLabel,
  assignmentMeta,
} from '@/features/assignments/ui';

interface FormState {
  class_id: string;
  subject_id: string;
  title: string;
  instructions: string;
  due_at: string;
  max_score: string;
  publish: boolean;
}

const EMPTY_FORM: FormState = {
  class_id: '',
  subject_id: '',
  title: '',
  instructions: '',
  due_at: '',
  max_score: '100',
  publish: false,
};

/** ISO timestamp -> value for <input type="datetime-local"> (local time). */
function toLocalInput(value: string | null): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export default function TeacherAssignmentsPage() {
  const [items, setItems] = useState<Assignment[] | null>(null);
  const [classes, setClasses] = useState<TeacherClass[]>([]);
  // Subject options per class, merged from my-classes and results/options
  // (either source may be the one that knows a class's subjects).
  const [subjectsByClass, setSubjectsByClass] = useState<
    Record<number, { id: number; name: string }[]>
  >({});
  const [loadError, setLoadError] = useState('');
  const [form, setForm] = useState<FormState>(EMPTY_FORM);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [notice, setNotice] = useState('');
  const [actionError, setActionError] = useState('');
  const [busyId, setBusyId] = useState<number | null>(null);
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      setItems(await assignmentsService.teacherList());
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(parseApiError(err, 'Could not load assignments.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
    // Class/subject options for the form; failure leaves the selects
    // empty with the list error surface above still usable.
    void (async () => {
      const merged: Record<number, Map<number, string>> = {};
      const add = (classId: number, subjectId: number, name: string) => {
        merged[classId] ??= new Map();
        merged[classId].set(subjectId, name);
      };
      try {
        const myClasses = await teacherService.myClasses();
        setClasses(myClasses);
        for (const cls of myClasses) {
          for (const subject of cls.subjects ?? []) {
            add(cls.id, subject.id, subject.name);
          }
        }
      } catch {
        /* selects stay empty; form validation will say so */
      }
      try {
        const options = await teacherService.resultsOptions();
        for (const pair of options.assignments ?? []) {
          add(pair.class_id, pair.subject_id, pair.subject_name);
        }
      } catch {
        /* my-classes subjects may already cover it */
      }
      setSubjectsByClass(
        Object.fromEntries(
          Object.entries(merged).map(([classId, subjects]) => [
            Number(classId),
            [...subjects.entries()].map(([id, name]) => ({ id, name })),
          ])
        )
      );
    })();
  }, [load]);

  const subjectOptions = useMemo(() => {
    const classId = Number(form.class_id);
    if (!classId) return [];
    return (subjectsByClass[classId] ?? []).map((subject) => ({
      value: String(subject.id),
      label: subject.name,
    }));
  }, [form.class_id, subjectsByClass]);

  function resetForm() {
    setForm(EMPTY_FORM);
    setEditingId(null);
    setFile(null);
    if (fileInputRef.current) fileInputRef.current.value = '';
    setFormError('');
    setFieldErrors({});
  }

  function startEdit(assignment: Assignment) {
    setEditingId(assignment.id);
    setForm({
      class_id: assignment.class_id ? String(assignment.class_id) : '',
      subject_id: assignment.subject_id ? String(assignment.subject_id) : '',
      title: assignment.title ?? '',
      instructions: assignment.instructions ?? '',
      due_at: toLocalInput(assignment.due_at),
      max_score:
        assignment.max_score !== null && assignment.max_score !== undefined
          ? String(assignment.max_score)
          : '100',
      publish: false,
    });
    setFile(null);
    if (fileInputRef.current) fileInputRef.current.value = '';
    setFormError('');
    setFieldErrors({});
    setNotice('');
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    setFormError('');
    setFieldErrors({});
    setNotice('');
    const classId = Number(form.class_id);
    const subjectId = Number(form.subject_id);
    const maxScore = Number(form.max_score);
    const errors: Record<string, string> = {};
    if (!classId) errors.class_id = 'Choose a class.';
    if (!subjectId) errors.subject_id = 'Choose a subject.';
    if (!form.title.trim()) errors.title = 'Give the assignment a title.';
    if (form.max_score && (!Number.isFinite(maxScore) || maxScore <= 0)) {
      errors.max_score = 'Maximum score must be greater than zero.';
    }
    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors);
      return;
    }

    setSaving(true);
    try {
      const input = {
        class_id: classId,
        subject_id: subjectId,
        title: form.title.trim(),
        instructions: form.instructions.trim() || null,
        due_at: form.due_at ? new Date(form.due_at).toISOString() : null,
        max_score: form.max_score ? maxScore : null,
      };
      const saved =
        editingId !== null
          ? await assignmentsService.teacherUpdate(editingId, input, file)
          : await assignmentsService.teacherCreate(input, file);
      if (form.publish && saved.id && saved.status !== 'published') {
        await assignmentsService.teacherPublish(saved.id);
        setNotice('Assignment published. Students can now see and submit it.');
      } else {
        setNotice(
          editingId !== null
            ? 'Assignment saved.'
            : 'Assignment saved as a draft. Publish it when students should see it.'
        );
      }
      resetForm();
      await load();
    } catch (err) {
      const info = parseApiError(err, 'Could not save the assignment.');
      setFormError(info.message);
      setFieldErrors(info.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function onPublish(assignment: Assignment) {
    setBusyId(assignment.id);
    setActionError('');
    setNotice('');
    try {
      await assignmentsService.teacherPublish(assignment.id);
      setNotice(`“${assignment.title}” published.`);
      await load();
    } catch (err) {
      setActionError(
        parseApiError(err, 'Could not publish the assignment.').message
      );
    } finally {
      setBusyId(null);
    }
  }

  async function onDelete(assignment: Assignment) {
    setBusyId(assignment.id);
    setActionError('');
    setNotice('');
    try {
      await assignmentsService.teacherDelete(assignment.id);
      setConfirmDeleteId(null);
      if (editingId === assignment.id) resetForm();
      setNotice(`“${assignment.title}” deleted.`);
      await load();
    } catch (err) {
      setActionError(
        parseApiError(err, 'Could not delete the assignment.').message
      );
    } finally {
      setBusyId(null);
    }
  }

  return (
    <TeacherLayout>
      <div className="space-y-6">
        <PageHeader
          title="Assignments"
          subtitle="Set work for your classes, publish it, and grade submissions."
        />
        {notice && <Alert variant="success">{notice}</Alert>}
        {actionError && <Alert variant="error">{actionError}</Alert>}
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        <Card>
          <CardHeader>
            <CardTitle>
              {editingId !== null ? 'Edit assignment' : 'New assignment'}
            </CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={onSubmit} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-2">
                <Select
                  label="Class"
                  name="class_id"
                  value={form.class_id}
                  onChange={(e) =>
                    setForm({ ...form, class_id: e.target.value, subject_id: '' })
                  }
                  options={classes.map((cls) => ({
                    value: String(cls.id),
                    label: cls.section ? `${cls.name} ${cls.section}` : cls.name,
                  }))}
                  placeholder="Choose a class"
                  error={fieldErrors.class_id}
                  required
                />
                <Select
                  label="Subject"
                  name="subject_id"
                  value={form.subject_id}
                  onChange={(e) =>
                    setForm({ ...form, subject_id: e.target.value })
                  }
                  options={subjectOptions}
                  placeholder={
                    form.class_id
                      ? 'Choose a subject'
                      : 'Choose a class first'
                  }
                  error={fieldErrors.subject_id}
                  required
                />
              </div>
              {classes.length === 0 && (
                <p className="text-sm text-neutral-500">
                  No classes are assigned to you yet, so there is nowhere to
                  set an assignment. Contact the school office if this is
                  wrong.
                </p>
              )}
              <Input
                label="Title"
                name="title"
                value={form.title}
                onChange={(e) => setForm({ ...form, title: e.target.value })}
                error={fieldErrors.title}
                required
              />
              <Textarea
                label="Instructions"
                name="instructions"
                value={form.instructions}
                onChange={(e) =>
                  setForm({ ...form, instructions: e.target.value })
                }
                error={fieldErrors.instructions}
                rows={4}
                placeholder="What should students do?"
              />
              <div className="grid gap-4 md:grid-cols-2">
                <Input
                  label="Due date and time"
                  name="due_at"
                  type="datetime-local"
                  value={form.due_at}
                  onChange={(e) => setForm({ ...form, due_at: e.target.value })}
                  error={fieldErrors.due_at}
                />
                <Input
                  label="Maximum score"
                  name="max_score"
                  type="number"
                  min="1"
                  step="any"
                  value={form.max_score}
                  onChange={(e) =>
                    setForm({ ...form, max_score: e.target.value })
                  }
                  error={fieldErrors.max_score}
                />
              </div>
              <div>
                <label htmlFor="assignment-attachment" className="label">
                  Attachment (optional)
                </label>
                <input
                  id="assignment-attachment"
                  ref={fileInputRef}
                  type="file"
                  accept=".pdf,.doc,.docx,.txt,.png,.jpg,.jpeg"
                  className="input"
                  onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                />
                {fieldErrors.attachment && (
                  <p className="error-text" role="alert">
                    {fieldErrors.attachment}
                  </p>
                )}
              </div>
              <label className="flex items-center gap-2 text-sm text-neutral-700">
                <input
                  type="checkbox"
                  checked={form.publish}
                  onChange={(e) =>
                    setForm({ ...form, publish: e.target.checked })
                  }
                />
                Publish immediately (students can see and submit it)
              </label>
              <div className="flex flex-wrap gap-3">
                <Button type="submit" isLoading={saving}>
                  {editingId !== null
                    ? 'Save changes'
                    : form.publish
                      ? 'Create and publish'
                      : 'Save draft'}
                </Button>
                {editingId !== null && (
                  <Button type="button" variant="outline" onClick={resetForm}>
                    Cancel editing
                  </Button>
                )}
              </div>
            </form>
          </CardContent>
        </Card>

        {items === null && !loadError ? (
          <div className="flex items-center gap-3 py-6">
            <Spinner /> <span>Loading assignments…</span>
          </div>
        ) : items !== null && items.length === 0 ? (
          <Card>
            <CardContent>
              <EmptyState
                title="No assignments yet"
                description="Create your first assignment with the form above."
              />
            </CardContent>
          </Card>
        ) : items !== null ? (
          <Card>
            <CardContent>
              <ul className="divide-y divide-neutral-100">
                {items.map((assignment) => (
                  <li key={assignment.id} className="py-4 space-y-2">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium text-neutral-900">
                        {assignment.title}
                      </span>
                      <AssignmentStatusBadge status={assignment.status} />
                    </div>
                    <p className="text-sm text-neutral-500">
                      {assignmentMeta(assignment)}
                      {assignmentMeta(assignment) ? ' · ' : ''}
                      <DueLabel assignment={assignment} /> · Max score{' '}
                      {formatScore(assignment.max_score)}
                      {assignment.submissions_count !== null &&
                      assignment.submissions_count !== undefined
                        ? ` · ${assignment.submissions_count} submission(s)`
                        : ''}
                    </p>
                    <div className="flex flex-wrap gap-2">
                      <Link
                        href={`/teacher/assignments/${assignment.id}`}
                        className="btn-outline btn-sm inline-flex"
                      >
                        Submissions
                      </Link>
                      {assignment.status === 'draft' && (
                        <>
                          <Button
                            type="button"
                            size="sm"
                            isLoading={busyId === assignment.id}
                            onClick={() => void onPublish(assignment)}
                          >
                            Publish
                          </Button>
                          <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => startEdit(assignment)}
                          >
                            Edit
                          </Button>
                          {confirmDeleteId === assignment.id ? (
                            <>
                              <Button
                                type="button"
                                variant="danger"
                                size="sm"
                                isLoading={busyId === assignment.id}
                                onClick={() => void onDelete(assignment)}
                              >
                                Confirm delete
                              </Button>
                              <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => setConfirmDeleteId(null)}
                              >
                                Keep
                              </Button>
                            </>
                          ) : (
                            <Button
                              type="button"
                              variant="ghost"
                              size="sm"
                              onClick={() => setConfirmDeleteId(assignment.id)}
                            >
                              Delete
                            </Button>
                          )}
                        </>
                      )}
                      {(assignment.has_attachment ||
                        assignment.attachment_name) && (
                        <DownloadButton
                          label="Attachment"
                          onDownload={() =>
                            assignmentsService.downloadTeacherAttachment(
                              assignment
                            )
                          }
                        />
                      )}
                    </div>
                  </li>
                ))}
              </ul>
            </CardContent>
          </Card>
        ) : null}
      </div>
    </TeacherLayout>
  );
}
