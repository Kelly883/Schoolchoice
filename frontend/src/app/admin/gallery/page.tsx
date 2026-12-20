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
  communicationsService,
  formatDateTime,
  type GalleryItem,
} from '@/lib/api/communications';

interface FormState {
  title: string;
  caption: string;
  category: string;
  is_featured: boolean;
  media_type: 'image' | 'video';
  video_url: string;
}

const emptyForm: FormState = {
  title: '',
  caption: '',
  category: '',
  is_featured: false,
  media_type: 'image',
  video_url: '',
};

export default function AdminGalleryPage() {
  const [items, setItems] = useState<GalleryItem[] | null>(null);
  const { toast } = useToast();
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [loadError, setLoadError] = useState('');
  const [form, setForm] = useState<FormState>(emptyForm);
  const [image, setImage] = useState<File | null>(null);
  const [editing, setEditing] = useState<GalleryItem | null>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      const result = await communicationsService.getAdminGalleryPage({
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
      setLoadError(parseApiError(err, 'Could not load the gallery.').message);
    }
  }, [search, page]);

  useEffect(() => {
    const run = async () => {
      await load();
    };
    void run();
  }, [load]);

  function startEdit(item: GalleryItem) {
    setEditing(item);
    setImage(null);
    setForm({
      title: item.title,
      caption: item.caption ?? '',
      category: item.category ?? '',
      is_featured: item.is_featured,
      media_type: item.media_type ?? 'image',
      video_url: item.video_url ?? '',
    });
    setFormError('');
    setFieldErrors({});
  }

  function resetForm() {
    setEditing(null);
    setForm(emptyForm);
    setImage(null);
    setFormError('');
    setFieldErrors({});
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    if (form.media_type === 'image' && !editing?.image_url && !image) {
      setFieldErrors({ image: 'Choose an image to upload.' });
      return;
    }
    if (form.media_type === 'video' && !form.video_url.trim()) {
      setFieldErrors({
        video_url: 'Enter a YouTube or Vimeo video URL.',
      });
      return;
    }
    setSaving(true);
    setFormError('');
    setFieldErrors({});
    const input = {
      title: form.title.trim(),
      caption: form.caption.trim() || null,
      category: form.category.trim() || null,
      is_featured: form.is_featured,
      media_type: form.media_type,
      video_url:
        form.media_type === 'video' ? form.video_url.trim() || null : null,
      image,
    };
    try {
      if (editing) {
        await communicationsService.updateGalleryItem(editing.id, input);
        toast({ title: 'Gallery item updated.', variant: 'success' });
      } else {
        await communicationsService.createGalleryItem(input);
        toast({ title: 'Gallery item added.', variant: 'success' });
      }
      resetForm();
      await load();
    } catch (err) {
      const parsed = parseApiError(err, 'Could not save the gallery item.');
      setFormError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    setDeletingId(id);
    try {
      await communicationsService.deleteGalleryItem(id);
      setConfirmDeleteId(null);
      if (editing?.id === id) resetForm();
      toast({ title: 'Gallery item deleted.', variant: 'success' });
      await load();
    } catch (err) {
      setLoadError(parseApiError(err, 'Could not delete the gallery item.').message);
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Gallery"
          subtitle="Photos and videos shown on the public website; featured items are highlighted."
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
          placeholder="Search gallery"
        />

        <Card>
          <CardHeader>
            <CardTitle>{editing ? 'Edit gallery item' : 'Add gallery item'}</CardTitle>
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
                  label="Category"
                  name="category"
                  value={form.category}
                  onChange={(e) => setForm({ ...form, category: e.target.value })}
                  error={fieldErrors.category}
                />
              </div>
              <Textarea
                label="Caption"
                name="caption"
                value={form.caption}
                onChange={(e) => setForm({ ...form, caption: e.target.value })}
                error={fieldErrors.caption}
              />
              <fieldset>
                <legend className="mb-1.5 text-sm font-semibold text-neutral-700">
                  Media type
                </legend>
                <div className="flex gap-6 text-sm">
                  <label className="flex items-center gap-2">
                    <input
                      type="radio"
                      name="media_type"
                      checked={form.media_type === 'image'}
                      onChange={() => setForm({ ...form, media_type: 'image' })}
                    />
                    Photo upload
                  </label>
                  <label className="flex items-center gap-2">
                    <input
                      type="radio"
                      name="media_type"
                      checked={form.media_type === 'video'}
                      onChange={() => setForm({ ...form, media_type: 'video' })}
                    />
                    Video (YouTube / Vimeo)
                  </label>
                </div>
              </fieldset>
              {form.media_type === 'video' && (
                <Input
                  label="Video URL (YouTube or Vimeo)"
                  name="video_url"
                  type="url"
                  value={form.video_url}
                  onChange={(e) =>
                    setForm({ ...form, video_url: e.target.value })
                  }
                  error={fieldErrors.video_url}
                  placeholder="https://www.youtube.com/watch?v=…"
                  required
                />
              )}
              <Input
                label={
                  form.media_type === 'video'
                    ? 'Poster image (optional, JPG/PNG/WebP, max 5 MB)'
                    : editing
                      ? 'Replace image (JPG, PNG or WebP, max 5 MB)'
                      : 'Image (JPG, PNG or WebP, max 5 MB)'
                }
                name="image"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                onChange={(e) => setImage(e.target.files?.[0] ?? null)}
                error={fieldErrors.image}
              />
              {editing?.image_url && (
                // eslint-disable-next-line @next/next/no-img-element
                <img
                  src={editing.image_url}
                  alt={editing.title}
                  className="h-24 w-36 rounded object-cover"
                />
              )}
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={form.is_featured}
                  onChange={(e) => setForm({ ...form, is_featured: e.target.checked })}
                />
                Featured
              </label>
              <div className="flex gap-3">
                <Button type="submit" isLoading={saving}>
                  {editing ? 'Save changes' : 'Add item'}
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
            <CardTitle>All gallery items</CardTitle>
          </CardHeader>
          <CardContent>
            {items === null && !loadError ? (
              <div className="flex items-center gap-3 py-6">
                <Spinner /> <span>Loading gallery…</span>
              </div>
            ) : items !== null && items.length === 0 ? (
              <EmptyState title="No gallery items yet" description="Add the first photo or video above." />
            ) : (
              <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                {(items ?? []).map((item) => (
                  <div key={item.id} className="overflow-hidden rounded-lg border">
                    {item.media_type === 'video' && item.video_embed_url ? (
                      <iframe
                        src={item.video_embed_url}
                        title={item.title}
                        className="h-40 w-full"
                        loading="lazy"
                        referrerPolicy="strict-origin-when-cross-origin"
                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                        allowFullScreen
                      />
                    ) : item.image_url ? (
                      /* eslint-disable-next-line @next/next/no-img-element */
                      <img
                        src={item.image_url}
                        alt={item.title}
                        className="h-40 w-full object-cover"
                      />
                    ) : (
                      <div className="flex h-40 items-center justify-center bg-neutral-100 text-neutral-500">
                        Video
                      </div>
                    )}
                    <div className="space-y-1 p-3">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{item.title}</span>
                        {item.media_type === 'video' && <Badge>Video</Badge>}
                        {item.is_featured && <Badge variant="primary">Featured</Badge>}
                        {item.category && <Badge>{item.category}</Badge>}
                      </div>
                      {item.caption && (
                        <p className="text-sm text-neutral-600">{item.caption}</p>
                      )}
                      {item.uploaded_at && (
                        <p className="text-xs text-neutral-500">
                          {formatDateTime(item.uploaded_at)}
                        </p>
                      )}
                      <div className="flex gap-2 pt-1">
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
                            <Button size="sm" variant="ghost" onClick={() => setConfirmDeleteId(null)}>
                              Keep
                            </Button>
                          </>
                        ) : (
                          <Button size="sm" variant="ghost" onClick={() => setConfirmDeleteId(item.id)}>
                            Delete
                          </Button>
                        )}
                      </div>
                    </div>
                  </div>
                ))}
              </div>
            )}
            <div className="mt-4">
              <Pager
                page={page}
                lastPage={lastPage}
                total={total}
                onPageChange={setPage}
                itemLabel="gallery items"
              />
            </div>
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
