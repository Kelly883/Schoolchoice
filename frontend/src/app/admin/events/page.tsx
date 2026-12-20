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
  Pager,
  SearchBar,
  Spinner,
  useToast,
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import { isFormDirty, useUnsavedChanges } from '@/lib/hooks/useUnsavedChanges';
import {
  communicationsService,
  formatDateTime,
  toDateTimeLocal,
  type SchoolEvent,
} from '@/lib/api/communications';

interface FormState {
  title: string;
  description: string;
  event_date: string;
  end_date: string;
  location: string;
  is_public: boolean;
  remove_image: boolean;
}

const emptyForm: FormState = {
  title: '',
  description: '',
  event_date: '',
  end_date: '',
  location: '',
  is_public: true,
  remove_image: false,
};

export default function AdminEventsPage() {
  const [items, setItems] = useState<SchoolEvent[] | null>(null);
  const { toast } = useToast();
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [loadError, setLoadError] = useState('');
  const [form, setForm] = useState<FormState>(emptyForm);
  const [image, setImage] = useState<File | null>(null);
  const [editing, setEditing] = useState<SchoolEvent | null>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const [baseline, setBaseline] = useState<FormState>(emptyForm);
  useUnsavedChanges(
    isFormDirty(form, baseline) || image !== null,
    'You have unsaved changes to this form. Leave this page and lose them?'
  );

  const load = useCallback(async () => {
    try {
      const result = await communicationsService.getAdminEventsPage({
        search: search || undefined,
        page,
        per_page: 20,
      });
      setItems(result.items);
      setLastPage(result.lastPage);
      setTotal(result.total);
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(parseApiError(err, 'Could not load events.').message);
    }
  }, [search, page]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  function startEdit(e: SchoolEvent) {
    setEditing(e);
    setImage(null);
    const editForm = {
      title: e.title,
      description: e.description ?? '',
      event_date: toDateTimeLocal(e.event_date),
      end_date: toDateTimeLocal(e.end_date),
      location: e.location ?? '',
      is_public: e.is_public,
      remove_image: false,
    };
    setForm(editForm);
    setBaseline(editForm);
    setFormError('');
    setFieldErrors({});
  }

  function resetForm() {
    setEditing(null);
    setForm(emptyForm);
    setBaseline(emptyForm);
    setImage(null);
    setFormError('');
    setFieldErrors({});
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setFormError('');
    setFieldErrors({});
    const input = {
      title: form.title.trim(),
      description: form.description.trim() || null,
      event_date: form.event_date ? new Date(form.event_date).toISOString() : '',
      end_date: form.end_date ? new Date(form.end_date).toISOString() : null,
      location: form.location.trim() || null,
      is_public: form.is_public,
      image,
      remove_image: form.remove_image,
    };
    try {
      if (editing) {
        await communicationsService.updateEvent(editing.id, input);
        toast({ title: 'Event updated.', variant: 'success' });
      } else {
        await communicationsService.createEvent(input);
        toast({ title: 'Event created.', variant: 'success' });
      }
      resetForm();
      await load();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not save the event.');
      setFormError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    setDeletingId(id);
    try {
      await communicationsService.deleteEvent(id);
      setConfirmDeleteId(null);
      if (editing?.id === id) resetForm();
      toast({ title: 'Event deleted.', variant: 'success' });
      await load();
    } catch (err) {
      setLoadError(parseApiError(err, 'Could not delete the event.').message);
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Events"
          subtitle="Public events appear on the website and the parent calendar."
        />
        {loadError && (
          <Alert variant="error">
            {loadError}{' '}
            <button type="button" className="underline" onClick={() => void load()}>
              Retry
            </button>
          </Alert>
        )}

        <SearchBar
          value={search}
          onSearch={(term) => {
            setSearch(term);
            setPage(1);
          }}
          placeholder="Search events"
        />

        <Card>
          <CardHeader>
            <CardTitle>{editing ? 'Edit event' : 'New event'}</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSubmit} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <Input
                label="Title"
                name="title"
                value={form.title}
                onChange={(e) => setForm({ ...form, title: e.target.value })}
                error={fieldErrors.title}
                required
              />
              <Textarea
                label="Description"
                name="description"
                value={form.description}
                onChange={(e) => setForm({ ...form, description: e.target.value })}
                error={fieldErrors.description}
              />
              <div className="grid gap-4 md:grid-cols-2">
                <Input
                  label="Starts"
                  name="event_date"
                  type="datetime-local"
                  value={form.event_date}
                  onChange={(e) => setForm({ ...form, event_date: e.target.value })}
                  error={fieldErrors.event_date}
                  required
                />
                <Input
                  label="Ends (optional)"
                  name="end_date"
                  type="datetime-local"
                  value={form.end_date}
                  onChange={(e) => setForm({ ...form, end_date: e.target.value })}
                  error={fieldErrors.end_date}
                />
                <Input
                  label="Location"
                  name="location"
                  value={form.location}
                  onChange={(e) => setForm({ ...form, location: e.target.value })}
                  error={fieldErrors.location}
                />
                <Input
                  label="Image (JPG, PNG or WebP, max 5 MB)"
                  name="image"
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  onChange={(e) => setImage(e.target.files?.[0] ?? null)}
                  error={fieldErrors.image}
                />
              </div>
              {editing?.image_url && (
                <div className="flex items-center gap-4">
                  {/* eslint-disable-next-line @next/next/no-img-element */}
                  <img
                    src={editing.image_url}
                    alt={editing.title}
                    className="h-16 w-24 rounded object-cover"
                  />
                  <label className="flex items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      checked={form.remove_image}
                      onChange={(e) => setForm({ ...form, remove_image: e.target.checked })}
                    />
                    Remove current image
                  </label>
                </div>
              )}
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={form.is_public}
                  onChange={(e) => setForm({ ...form, is_public: e.target.checked })}
                />
                Public (website + parent calendar)
              </label>
              <div className="flex gap-3">
                <Button type="submit" isLoading={saving}>
                  {editing ? 'Save changes' : 'Create event'}
                </Button>
                {editing && (
                  <Button type="button" variant="outline" onClick={resetForm}>
                    Cancel edit
                  </Button>
                )}
              </div>
            </form>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>All events</CardTitle>
          </CardHeader>
          <CardContent>
            {items === null && !loadError ? (
              <div className="flex items-center gap-3 py-6">
                <Spinner /> <span>Loading events…</span>
              </div>
            ) : items !== null && items.length === 0 ? (
              <EmptyState title="No events yet" description="Create the first event above." />
            ) : (
              <ul className="divide-y">
                {(items ?? []).map((e) => (
                  <li key={e.id} className="flex gap-4 py-4">
                    {e.image_url && (
                      // eslint-disable-next-line @next/next/no-img-element
                      <img
                        src={e.image_url}
                        alt={e.title}
                        className="h-16 w-24 shrink-0 rounded object-cover"
                      />
                    )}
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{e.title}</span>
                        <Badge variant={e.is_public ? 'success' : 'neutral'}>
                          {e.is_public ? 'Public' : 'Internal'}
                        </Badge>
                      </div>
                      <p className="mt-1 text-sm text-neutral-600">
                        {formatDateTime(e.event_date)}
                        {e.end_date ? ` – ${formatDateTime(e.end_date)}` : ''}
                        {e.location ? ` · ${e.location}` : ''}
                      </p>
                      {e.description && (
                        <p className="mt-1 whitespace-pre-wrap text-sm text-neutral-600">
                          {e.description}
                        </p>
                      )}
                      <div className="mt-2 flex gap-2">
                        <Button size="sm" variant="outline" onClick={() => startEdit(e)}>
                          Edit
                        </Button>
                        {confirmDeleteId === e.id ? (
                          <>
                            <Button
                              size="sm"
                              variant="danger"
                              isLoading={deletingId === e.id}
                              onClick={() => void handleDelete(e.id)}
                            >
                              Confirm delete
                            </Button>
                            <Button size="sm" variant="ghost" onClick={() => setConfirmDeleteId(null)}>
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button size="sm" variant="ghost" onClick={() => setConfirmDeleteId(e.id)}>
                            Delete
                          </Button>
                        )}
                      </div>
                    </div>
                  </li>
                ))}
              </ul>
            )}
            <div className="mt-4">
              <Pager
                page={page}
                lastPage={lastPage}
                total={total}
                onPageChange={setPage}
                itemLabel="events"
              />
            </div>
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
