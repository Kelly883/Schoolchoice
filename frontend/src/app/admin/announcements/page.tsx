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
  Pager,
  SearchBar,
  Spinner,
  useToast,
  Textarea,
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  communicationsService,
  formatDateTime,
  toDateTimeLocal,
  type Announcement,
  type AnnouncementAudience,
  type ClassOption,
} from '@/lib/api/communications';

interface FormState {
  title: string;
  content: string;
  audience: AnnouncementAudience;
  class_id: string;
  is_published: boolean;
  is_pinned: boolean;
  published_at: string;
  expires_at: string;
}

const emptyForm: FormState = {
  title: '',
  content: '',
  audience: 'all',
  class_id: '',
  is_published: true,
  is_pinned: false,
  published_at: '',
  expires_at: '',
};

function audienceLabel(a: Announcement): string {
  if (a.audience === 'parents') return 'All parents';
  if (a.audience === 'teachers') return 'All teachers';
  if (a.audience === 'class') return a.class_name ? `Class: ${a.class_name}` : 'One class';
  return 'Everyone';
}

function statusLabel(a: Announcement): { label: string; variant: 'success' | 'warning' | 'neutral' } {
  if (!a.is_published) return { label: 'Draft', variant: 'neutral' };
  if (a.published_at && new Date(a.published_at).getTime() > Date.now()) {
    return { label: 'Scheduled', variant: 'warning' };
  }
  if (a.expires_at && new Date(a.expires_at).getTime() <= Date.now()) {
    return { label: 'Expired', variant: 'neutral' };
  }
  return { label: 'Published', variant: 'success' };
}

export default function AdminAnnouncementsPage() {
  const [items, setItems] = useState<Announcement[] | null>(null);
  const { toast } = useToast();
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [classes, setClasses] = useState<ClassOption[]>([]);
  const [loadError, setLoadError] = useState('');
  const [form, setForm] = useState<FormState>(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      const [announcements, classOptions] = await Promise.all([
        communicationsService.getAdminAnnouncementsPage({
          search: search || undefined,
          page,
          per_page: 20,
        }),
        communicationsService.getAnnouncementClasses(),
      ]);
      setItems(announcements.items);
      setLastPage(announcements.lastPage);
      setTotal(announcements.total);
      setClasses(classOptions);
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(parseApiError(err, 'Could not load announcements.').message);
    }
  }, [search, page]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  function startEdit(a: Announcement) {
    setEditingId(a.id);
    setForm({
      title: a.title,
      content: a.content,
      audience: a.audience,
      class_id: a.class_id ? String(a.class_id) : '',
      is_published: a.is_published,
      is_pinned: a.is_pinned,
      published_at: toDateTimeLocal(a.published_at),
      expires_at: toDateTimeLocal(a.expires_at),
    });
    setFormError('');
    setFieldErrors({});
  }

  function resetForm() {
    setEditingId(null);
    setForm(emptyForm);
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
      content: form.content.trim(),
      audience: form.audience,
      class_id: form.audience === 'class' && form.class_id ? Number(form.class_id) : null,
      is_published: form.is_published,
      is_pinned: form.is_pinned,
      published_at: form.published_at ? new Date(form.published_at).toISOString() : null,
      expires_at: form.expires_at ? new Date(form.expires_at).toISOString() : null,
    };
    try {
      if (editingId !== null) {
        await communicationsService.updateAnnouncement(editingId, input);
        toast({ title: 'Announcement updated.', variant: 'success' });
      } else {
        await communicationsService.createAnnouncement(input);
        toast({ title: 'Announcement created.', variant: 'success' });
      }
      resetForm();
      await load();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not save the announcement.');
      setFormError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    setDeletingId(id);
    try {
      await communicationsService.deleteAnnouncement(id);
      setConfirmDeleteId(null);
      if (editingId === id) resetForm();
      toast({ title: 'Announcement deleted.', variant: 'success' });
      await load();
    } catch (err) {
      setLoadError(parseApiError(err, 'Could not delete the announcement.').message);
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Announcements"
          subtitle="Publish notices to everyone, all parents, or one class."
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
          placeholder="Search announcements"
        />

        <Card>
          <CardHeader>
            <CardTitle>{editingId !== null ? 'Edit announcement' : 'New announcement'}</CardTitle>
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
                label="Content"
                name="content"
                value={form.content}
                onChange={(e) => setForm({ ...form, content: e.target.value })}
                error={fieldErrors.content}
                required
              />
              <div className="grid gap-4 md:grid-cols-2">
                <Select
                  label="Audience"
                  name="audience"
                  value={form.audience}
                  onChange={(e) =>
                    setForm({ ...form, audience: e.target.value as AnnouncementAudience })
                  }
                  options={[
                    { value: 'all', label: 'Everyone' },
                    { value: 'parents', label: 'All parents' },
                    { value: 'teachers', label: 'All teachers' },
                    { value: 'class', label: 'Parents of one class' },
                  ]}
                  error={fieldErrors.audience}
                />
                {form.audience === 'class' && (
                  <Select
                    label="Class"
                    name="class_id"
                    value={form.class_id}
                    onChange={(e) => setForm({ ...form, class_id: e.target.value })}
                    placeholder="Choose a class"
                    options={classes.map((c) => ({
                      value: String(c.id),
                      label: c.section ? `${c.name} ${c.section}` : c.name,
                    }))}
                    error={fieldErrors.class_id}
                    required
                  />
                )}
                <Input
                  label="Publish at (blank = now when published)"
                  name="published_at"
                  type="datetime-local"
                  value={form.published_at}
                  onChange={(e) => setForm({ ...form, published_at: e.target.value })}
                  error={fieldErrors.published_at}
                />
                <Input
                  label="Expires at (optional)"
                  name="expires_at"
                  type="datetime-local"
                  value={form.expires_at}
                  onChange={(e) => setForm({ ...form, expires_at: e.target.value })}
                  error={fieldErrors.expires_at}
                />
              </div>
              <div className="flex flex-wrap gap-6">
                <label className="flex items-center gap-2 text-sm">
                  <input
                    type="checkbox"
                    checked={form.is_published}
                    onChange={(e) => setForm({ ...form, is_published: e.target.checked })}
                  />
                  Published (unchecked = draft)
                </label>
                <label className="flex items-center gap-2 text-sm">
                  <input
                    type="checkbox"
                    checked={form.is_pinned}
                    onChange={(e) => setForm({ ...form, is_pinned: e.target.checked })}
                  />
                  Pin to top
                </label>
              </div>
              <div className="flex gap-3">
                <Button type="submit" isLoading={saving}>
                  {editingId !== null ? 'Save changes' : 'Create announcement'}
                </Button>
                {editingId !== null && (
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
            <CardTitle>All announcements</CardTitle>
          </CardHeader>
          <CardContent>
            {items === null && !loadError ? (
              <div className="flex items-center gap-3 py-6">
                <Spinner /> <span>Loading announcements…</span>
              </div>
            ) : items !== null && items.length === 0 ? (
              <EmptyState
                title="No announcements yet"
                description="Create the first announcement above."
              />
            ) : (
              <ul className="divide-y">
                {(items ?? []).map((a) => {
                  const status = statusLabel(a);
                  return (
                    <li key={a.id} className="py-4">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{a.title}</span>
                        {a.is_pinned && <Badge variant="primary">Pinned</Badge>}
                        <Badge variant={status.variant}>{status.label}</Badge>
                        <Badge>{audienceLabel(a)}</Badge>
                      </div>
                      <p className="mt-1 whitespace-pre-wrap text-sm text-neutral-600">
                        {a.content}
                      </p>
                      <p className="mt-1 text-xs text-neutral-500">
                        {a.published_at
                          ? `Publish date: ${formatDateTime(a.published_at)}`
                          : 'No publish date'}
                        {a.expires_at ? ` · Expires: ${formatDateTime(a.expires_at)}` : ''}
                        {a.publisher_name ? ` · By ${a.publisher_name}` : ''}
                      </p>
                      <div className="mt-2 flex gap-2">
                        <Button size="sm" variant="outline" onClick={() => startEdit(a)}>
                          Edit
                        </Button>
                        {confirmDeleteId === a.id ? (
                          <>
                            <Button
                              size="sm"
                              variant="danger"
                              isLoading={deletingId === a.id}
                              onClick={() => void handleDelete(a.id)}
                            >
                              Confirm delete
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => setConfirmDeleteId(null)}
                            >
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setConfirmDeleteId(a.id)}
                          >
                            Delete
                          </Button>
                        )}
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
            <div className="mt-4">
              <Pager
                page={page}
                lastPage={lastPage}
                total={total}
                onPageChange={setPage}
                itemLabel="announcements"
              />
            </div>
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
