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
import {
  testimonialsService,
  type Testimonial,
} from '@/lib/api/testimonials';

interface FormState {
  author_name: string;
  author_role: string;
  quote: string;
  is_published: boolean;
  sort_order: string;
}

const emptyForm: FormState = {
  author_name: '',
  author_role: '',
  quote: '',
  is_published: false,
  sort_order: '0',
};

export default function AdminTestimonialsPage() {
  const [items, setItems] = useState<Testimonial[] | null>(null);
  const { toast } = useToast();
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [loadError, setLoadError] = useState('');
  const [form, setForm] = useState<FormState>(emptyForm);
  const [editing, setEditing] = useState<Testimonial | null>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      const result = await testimonialsService.listPage({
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
      setLoadError(parseApiError(err, 'Could not load testimonials.').message);
    }
  }, [search, page]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  function startEdit(item: Testimonial) {
    setEditing(item);
    setForm({
      author_name: item.author_name,
      author_role: item.author_role ?? '',
      quote: item.quote,
      is_published: item.is_published,
      sort_order: String(item.sort_order),
    });
    setFormError('');
    setFieldErrors({});
  }

  function resetForm() {
    setEditing(null);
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
      author_name: form.author_name.trim(),
      author_role: form.author_role.trim() || null,
      quote: form.quote.trim(),
      is_published: form.is_published,
      sort_order: Number(form.sort_order) || 0,
    };
    try {
      if (editing) {
        await testimonialsService.update(editing.id, input);
        toast({ title: 'Testimonial updated.', variant: 'success' });
      } else {
        await testimonialsService.create(input);
        toast({ title: 'Testimonial added.', variant: 'success' });
      }
      resetForm();
      await load();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not save the testimonial.');
      setFormError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    setDeletingId(id);
    try {
      await testimonialsService.remove(id);
      setConfirmDeleteId(null);
      if (editing?.id === id) resetForm();
      toast({ title: 'Testimonial deleted.', variant: 'success' });
      await load();
    } catch (err) {
      setLoadError(parseApiError(err, 'Could not delete the testimonial.').message);
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Testimonials"
          subtitle="Published testimonials appear on the public homepage, in sort order. The section stays hidden until at least one is published."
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
          placeholder="Search testimonials"
        />

        <Card>
          <CardHeader>
            <CardTitle>{editing ? 'Edit testimonial' : 'Add testimonial'}</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSubmit} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-2">
                <Input
                  label="Author name"
                  name="author_name"
                  value={form.author_name}
                  onChange={(e) => setForm({ ...form, author_name: e.target.value })}
                  error={fieldErrors.author_name}
                  required
                />
                <Input
                  label="Author role (e.g. Parent, Primary 4)"
                  name="author_role"
                  value={form.author_role}
                  onChange={(e) => setForm({ ...form, author_role: e.target.value })}
                  error={fieldErrors.author_role}
                />
              </div>
              <Textarea
                label="Quote"
                name="quote"
                value={form.quote}
                onChange={(e) => setForm({ ...form, quote: e.target.value })}
                error={fieldErrors.quote}
                rows={3}
                required
              />
              <div className="flex flex-wrap items-end gap-6">
                <Input
                  label="Sort order (lower first)"
                  name="sort_order"
                  type="number"
                  min="0"
                  value={form.sort_order}
                  onChange={(e) => setForm({ ...form, sort_order: e.target.value })}
                  error={fieldErrors.sort_order}
                />
                <label className="flex items-center gap-2 pb-2 text-sm">
                  <input
                    type="checkbox"
                    checked={form.is_published}
                    onChange={(e) =>
                      setForm({ ...form, is_published: e.target.checked })
                    }
                  />
                  Published on homepage
                </label>
              </div>
              <div className="flex gap-3">
                <Button type="submit" isLoading={saving}>
                  {editing ? 'Save changes' : 'Add testimonial'}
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
            <CardTitle>All testimonials</CardTitle>
          </CardHeader>
          <CardContent>
            {items === null && !loadError ? (
              <div className="flex items-center gap-3 py-6">
                <Spinner /> <span>Loading testimonials…</span>
              </div>
            ) : items !== null && items.length === 0 ? (
              <EmptyState
                title="No testimonials yet"
                description="Add the first one above. Nothing is shown on the homepage until a testimonial is published."
              />
            ) : (
              <ul className="space-y-4">
                {(items ?? []).map((item) => (
                  <li key={item.id} className="rounded-lg border p-4">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium">{item.author_name}</span>
                      {item.author_role && (
                        <span className="text-sm text-neutral-500">
                          {item.author_role}
                        </span>
                      )}
                      {item.is_published ? (
                        <Badge variant="primary">Published</Badge>
                      ) : (
                        <Badge>Draft</Badge>
                      )}
                      <span className="text-xs text-neutral-500">
                        Sort {item.sort_order}
                      </span>
                    </div>
                    <p className="mt-2 text-neutral-600">“{item.quote}”</p>
                    <div className="flex gap-2 pt-3">
                      <Button size="sm" variant="outline" onClick={() => startEdit(item)}>
                        Edit
                      </Button>
                      {confirmDeleteId === item.id ? (
                        <>
                          <Button
                            size="sm"
                            variant="danger"
                            isLoading={deletingId === item.id}
                            onClick={() => void handleDelete(item.id)}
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
                          onClick={() => setConfirmDeleteId(item.id)}
                        >
                          Delete
                        </Button>
                      )}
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
                itemLabel="testimonials"
              />
            </div>
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
