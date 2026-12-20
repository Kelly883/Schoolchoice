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
  type NewsArticle,
} from '@/lib/api/communications';

interface FormState {
  title: string;
  slug: string;
  content: string;
  excerpt: string;
  category: string;
  is_published: boolean;
  published_at: string;
  remove_image: boolean;
}

const emptyForm: FormState = {
  title: '',
  slug: '',
  content: '',
  excerpt: '',
  category: '',
  is_published: false,
  published_at: '',
  remove_image: false,
};

export default function AdminNewsPage() {
  const [items, setItems] = useState<NewsArticle[] | null>(null);
  const { toast } = useToast();
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [loadError, setLoadError] = useState('');
  const [form, setForm] = useState<FormState>(emptyForm);
  const [image, setImage] = useState<File | null>(null);
  const [editing, setEditing] = useState<NewsArticle | null>(null);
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
      const result = await communicationsService.getAdminNewsPage({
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
      setLoadError(parseApiError(err, 'Could not load news.').message);
    }
  }, [search, page]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  function startEdit(a: NewsArticle) {
    setEditing(a);
    setImage(null);
    const editForm = {
      title: a.title,
      slug: a.slug,
      content: a.content,
      excerpt: a.excerpt ?? '',
      category: a.category ?? '',
      is_published: a.is_published,
      published_at: toDateTimeLocal(a.published_at),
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
      slug: form.slug.trim() || null,
      content: form.content.trim(),
      excerpt: form.excerpt.trim() || null,
      category: form.category.trim() || null,
      is_published: form.is_published,
      published_at: form.published_at ? new Date(form.published_at).toISOString() : null,
      image,
      remove_image: form.remove_image,
    };
    try {
      if (editing) {
        await communicationsService.updateNews(editing.id, input);
        toast({ title: 'Article updated.', variant: 'success' });
      } else {
        await communicationsService.createNews(input);
        toast({ title: 'Article created.', variant: 'success' });
      }
      resetForm();
      await load();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not save the article.');
      setFormError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    setDeletingId(id);
    try {
      await communicationsService.deleteNews(id);
      setConfirmDeleteId(null);
      if (editing?.id === id) resetForm();
      toast({ title: 'Article deleted.', variant: 'success' });
      await load();
    } catch (err) {
      setLoadError(parseApiError(err, 'Could not delete the article.').message);
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="News"
          subtitle="Published articles appear on the public website."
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
          placeholder="Search news"
        />

        <Card>
          <CardHeader>
            <CardTitle>{editing ? 'Edit article' : 'New article'}</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSubmit} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-2">
                <Input
                  label="Title"
                  name="title"
                  value={form.title}
                  onChange={(e) => setForm({ ...form, title: e.target.value })}
                  error={fieldErrors.title}
                  required
                />
                <Input
                  label="Slug (blank = from title)"
                  name="slug"
                  value={form.slug}
                  onChange={(e) => setForm({ ...form, slug: e.target.value })}
                  error={fieldErrors.slug}
                  helperText="Lowercase letters, numbers and hyphens."
                />
                <Input
                  label="Category"
                  name="category"
                  value={form.category}
                  onChange={(e) => setForm({ ...form, category: e.target.value })}
                  error={fieldErrors.category}
                />
                <Input
                  label="Publish date (blank = now when published)"
                  name="published_at"
                  type="datetime-local"
                  value={form.published_at}
                  onChange={(e) => setForm({ ...form, published_at: e.target.value })}
                  error={fieldErrors.published_at}
                />
              </div>
              <Textarea
                label="Excerpt"
                name="excerpt"
                value={form.excerpt}
                onChange={(e) => setForm({ ...form, excerpt: e.target.value })}
                error={fieldErrors.excerpt}
              />
              <Textarea
                label="Content"
                name="content"
                value={form.content}
                onChange={(e) => setForm({ ...form, content: e.target.value })}
                error={fieldErrors.content}
                required
              />
              <Input
                label="Featured image (JPG, PNG or WebP, max 5 MB)"
                name="image"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                onChange={(e) => setImage(e.target.files?.[0] ?? null)}
                error={fieldErrors.image}
              />
              {editing?.featured_image && (
                <div className="flex items-center gap-4">
                  {/* eslint-disable-next-line @next/next/no-img-element */}
                  <img
                    src={editing.featured_image}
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
                  checked={form.is_published}
                  onChange={(e) => setForm({ ...form, is_published: e.target.checked })}
                />
                Published (unchecked = draft, hidden from the website)
              </label>
              <div className="flex gap-3">
                <Button type="submit" isLoading={saving}>
                  {editing ? 'Save changes' : 'Create article'}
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
            <CardTitle>All articles</CardTitle>
          </CardHeader>
          <CardContent>
            {items === null && !loadError ? (
              <div className="flex items-center gap-3 py-6">
                <Spinner /> <span>Loading news…</span>
              </div>
            ) : items !== null && items.length === 0 ? (
              <EmptyState title="No articles yet" description="Create the first article above." />
            ) : (
              <ul className="divide-y">
                {(items ?? []).map((a) => (
                  <li key={a.id} className="flex gap-4 py-4">
                    {a.featured_image && (
                      // eslint-disable-next-line @next/next/no-img-element
                      <img
                        src={a.featured_image}
                        alt={a.title}
                        className="h-16 w-24 shrink-0 rounded object-cover"
                      />
                    )}
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{a.title}</span>
                        <Badge variant={a.is_published ? 'success' : 'neutral'}>
                          {a.is_published ? 'Published' : 'Draft'}
                        </Badge>
                        {a.category && <Badge>{a.category}</Badge>}
                      </div>
                      <p className="mt-1 text-sm text-neutral-600">
                        /news/{a.slug}
                        {a.published_at ? ` · ${formatDateTime(a.published_at)}` : ''}
                      </p>
                      {a.excerpt && (
                        <p className="mt-1 text-sm text-neutral-600">{a.excerpt}</p>
                      )}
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
                            <Button size="sm" variant="ghost" onClick={() => setConfirmDeleteId(null)}>
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button size="sm" variant="ghost" onClick={() => setConfirmDeleteId(a.id)}>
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
                itemLabel="articles"
              />
            </div>
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
