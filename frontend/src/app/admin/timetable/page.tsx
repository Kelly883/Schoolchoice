'use client';

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { AdminLayout } from '@/components/layout';
import { PageHeader } from '@/components/shared/PageHeader';
import { Alert, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, Input, Modal, Select, Spinner, useToast } from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  DAY_NAMES,
  timetableService,
  type AdminTimetable,
  type TimetableEntry,
} from '@/lib/api/timetable';

interface EntryForm {
  class_id: string;
  subject_id: string;
  teacher_id: string;
  day_of_week: string;
  start_time: string;
  end_time: string;
  room: string;
}

const emptyForm: EntryForm = {
  class_id: '',
  subject_id: '',
  teacher_id: '',
  day_of_week: '1',
  start_time: '08:00',
  end_time: '08:40',
  room: '',
};

export default function AdminTimetablePage() {
  const { toast } = useToast();
  const [data, setData] = useState<AdminTimetable | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [filterClassId, setFilterClassId] = useState('');
  const [form, setForm] = useState<EntryForm>(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [confirmDelete, setConfirmDelete] = useState<TimetableEntry | null>(null);
  const [deleting, setDeleting] = useState(false);

  const load = useCallback(async (classId?: number) => {
    setLoading(true);
    setError(null);
    try {
      setData(await timetableService.adminList(classId));
    } catch (err) {
      setError(parseApiError(err, 'Could not load the timetable.').message);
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

  const entriesByDay = useMemo(() => {
    const entries = data?.entries ?? [];
    return DAY_NAMES.map((dayName, index) => ({
      dayName,
      entries: entries.filter((entry) => entry.day_of_week === index + 1),
    })).filter((group) => group.entries.length > 0);
  }, [data]);

  function startEdit(entry: TimetableEntry) {
    setEditingId(entry.id);
    setFormError(null);
    setFieldErrors({});
    setForm({
      class_id: String(entry.class_id),
      subject_id: String(entry.subject_id),
      teacher_id: entry.teacher_id ? String(entry.teacher_id) : '',
      day_of_week: String(entry.day_of_week),
      start_time: entry.start_time,
      end_time: entry.end_time,
      room: entry.room ?? '',
    });
  }

  function resetForm() {
    setEditingId(null);
    setForm(emptyForm);
    setFormError(null);
    setFieldErrors({});
  }

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setFormError(null);
    setFieldErrors({});
    const input = {
      class_id: Number(form.class_id),
      subject_id: Number(form.subject_id),
      teacher_id: form.teacher_id ? Number(form.teacher_id) : null,
      day_of_week: Number(form.day_of_week),
      start_time: form.start_time,
      end_time: form.end_time,
      room: form.room.trim() || null,
    };
    try {
      if (editingId !== null) {
        await timetableService.update(editingId, input);
        toast({ title: 'Timetable entry updated.', variant: 'success' });
      } else {
        await timetableService.create(input);
        toast({ title: 'Timetable entry added.', variant: 'success' });
      }
      resetForm();
      await load(filterClassId ? Number(filterClassId) : undefined);
    } catch (err) {
      const info = parseApiError(err, 'Could not save the timetable entry.');
      setFormError(info.message);
      setFieldErrors(info.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function onDelete(entry: TimetableEntry) {
    setDeleting(true);
    try {
      await timetableService.remove(entry.id);
      if (editingId === entry.id) resetForm();
      setConfirmDelete(null);
      toast({ title: 'Timetable entry deleted.', variant: 'success' });
      await load(filterClassId ? Number(filterClassId) : undefined);
    } catch (err) {
      setError(parseApiError(err, 'Could not delete the timetable entry.').message);
    } finally {
      setDeleting(false);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader title="Timetable" subtitle="Weekly lessons per class. Parents see their own children's class timetable." />

        {loading && (
          <div className="flex items-center gap-3 text-neutral-600">
            <Spinner /> Loading timetable…
          </div>
        )}

        {!loading && error && (
          <Alert variant="error" title="Timetable unavailable">
            <p>{error}</p>
            <Button variant="outline" size="sm" className="mt-3" onClick={() => load()}>
              Try again
            </Button>
          </Alert>
        )}

        {!loading && !error && data && (
          <>

            <Card>
              <CardHeader>
                <CardTitle>{editingId !== null ? 'Edit lesson' : 'Add lesson'}</CardTitle>
              </CardHeader>
              <CardContent>
                {data.classes.length === 0 || data.subjects.length === 0 ? (
                  <EmptyState
                    title="Classes and subjects needed first"
                    description="Create at least one class and one subject before building the timetable."
                  />
                ) : (
                  <form onSubmit={onSubmit} className="grid sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    {formError && (
                      <div className="sm:col-span-2 lg:col-span-3">
                        <Alert variant="error">{formError}</Alert>
                      </div>
                    )}
                    <Select
                      label="Class"
                      name="class_id"
                      value={form.class_id}
                      onChange={(e) => setForm({ ...form, class_id: e.target.value })}
                      options={data.classes.map((c) => ({ value: String(c.id), label: c.name }))}
                      placeholder="Select class"
                      error={fieldErrors.class_id}
                      required
                    />
                    <Select
                      label="Subject"
                      name="subject_id"
                      value={form.subject_id}
                      onChange={(e) => setForm({ ...form, subject_id: e.target.value })}
                      options={data.subjects.map((s) => ({ value: String(s.id), label: s.name }))}
                      placeholder="Select subject"
                      error={fieldErrors.subject_id}
                      required
                    />
                    <Select
                      label="Teacher (optional)"
                      name="teacher_id"
                      value={form.teacher_id}
                      onChange={(e) => setForm({ ...form, teacher_id: e.target.value })}
                      options={data.teachers.map((t) => ({ value: String(t.id), label: t.name }))}
                      placeholder="No teacher"
                      error={fieldErrors.teacher_id}
                    />
                    <Select
                      label="Day"
                      name="day_of_week"
                      value={form.day_of_week}
                      onChange={(e) => setForm({ ...form, day_of_week: e.target.value })}
                      options={DAY_NAMES.map((day, index) => ({ value: String(index + 1), label: day }))}
                      error={fieldErrors.day_of_week}
                      required
                    />
                    <Input
                      label="Start time"
                      name="start_time"
                      type="time"
                      value={form.start_time}
                      onChange={(e) => setForm({ ...form, start_time: e.target.value })}
                      error={fieldErrors.start_time}
                      required
                    />
                    <Input
                      label="End time"
                      name="end_time"
                      type="time"
                      value={form.end_time}
                      onChange={(e) => setForm({ ...form, end_time: e.target.value })}
                      error={fieldErrors.end_time}
                      required
                    />
                    <Input
                      label="Room (optional)"
                      name="room"
                      value={form.room}
                      onChange={(e) => setForm({ ...form, room: e.target.value })}
                      error={fieldErrors.room}
                    />
                    <div className="flex items-end gap-2">
                      <Button type="submit" isLoading={saving}>
                        {editingId !== null ? 'Save changes' : 'Add lesson'}
                      </Button>
                      {editingId !== null && (
                        <Button type="button" variant="outline" onClick={resetForm}>
                          Cancel
                        </Button>
                      )}
                    </div>
                  </form>
                )}
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Scheduled lessons</CardTitle>
              </CardHeader>
              <CardContent>
                <div className="max-w-xs mb-4">
                  <Select
                    label="Filter by class"
                    name="filter_class_id"
                    value={filterClassId}
                    onChange={(e) => {
                      setFilterClassId(e.target.value);
                      load(e.target.value ? Number(e.target.value) : undefined);
                    }}
                    options={data.classes.map((c) => ({ value: String(c.id), label: c.name }))}
                    placeholder="All classes"
                  />
                </div>
                {data.entries.length === 0 ? (
                  <EmptyState
                    title="No lessons scheduled"
                    description="Add the first lesson using the form above."
                  />
                ) : (
                  <div className="space-y-5">
                    {entriesByDay.map((group) => (
                      <div key={group.dayName}>
                        <h3 className="text-sm font-semibold text-neutral-900 mb-2">{group.dayName}</h3>
                        <ul className="divide-y divide-neutral-100">
                          {group.entries.map((entry) => (
                            <li key={entry.id} className="py-2 flex flex-wrap items-center justify-between gap-3">
                              <div>
                                <span className="font-medium text-neutral-900">{entry.subject_name ?? 'Subject'}</span>
                                <span className="text-sm text-neutral-500">
                                  {' '}· {entry.class_name ?? 'Class'}
                                  {entry.teacher_name ? ` · ${entry.teacher_name}` : ''}
                                  {entry.room ? ` · ${entry.room}` : ''}
                                </span>
                              </div>
                              <div className="flex items-center gap-3">
                                <span className="text-sm text-neutral-600 whitespace-nowrap">
                                  {entry.start_time} – {entry.end_time}
                                </span>
                                <Button variant="outline" size="sm" onClick={() => startEdit(entry)}>
                                  Edit
                                </Button>
                                <Button variant="danger" size="sm" onClick={() => setConfirmDelete(entry)}>
                                  Delete
                                </Button>
                              </div>
                            </li>
                          ))}
                        </ul>
                      </div>
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>
          </>
        )}
        <Modal
          isOpen={confirmDelete !== null}
          onClose={() => setConfirmDelete(null)}
          title="Delete timetable entry?"
          size="sm"
        >
          {confirmDelete && (
            <div className="space-y-4">
              <p className="text-sm text-neutral-600">
                Delete {confirmDelete.subject_name ?? 'this lesson'} on{' '}
                {DAY_NAMES[confirmDelete.day_of_week - 1]}{' '}
                {confirmDelete.start_time}
                {confirmDelete.class_name
                  ? ` for ${confirmDelete.class_name}`
                  : ''}
                ? This cannot be undone.
              </p>
              <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={() => setConfirmDelete(null)}>
                  Keep entry
                </Button>
                <Button
                  variant="danger"
                  isLoading={deleting}
                  onClick={() => void onDelete(confirmDelete)}
                >
                  Delete entry
                </Button>
              </div>
            </div>
          )}
        </Modal>
      </div>
    </AdminLayout>
  );
}
