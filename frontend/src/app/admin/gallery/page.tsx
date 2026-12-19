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
  Spinner,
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
}

const emptyForm: FormState = {
  title: '',
  caption: '',
  category: '',
  is_featured: false,
};

export default function AdminGalleryPage() {
  const [items, setItems] = useState<GalleryItem[] | null>(null);
  const [loadError, setLoadError] = useState('');
  const [form, setForm] = useState<FormState>(emptyForm);
  const [image, setImage] = useState<File | null>(null);
  const [editing, setEditing] = useState<GalleryItem | null>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [notice, setNotice] = useState('');
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  const load = useCallback(async () => {
    try {
      setItems(await communicationsService.getAdminGallery());
      setLoadError('');
    } catch (err) {
      setItems(null);
      setLoadError(parseApiError(err, 'Could not load the gallery.').message);
    }
  }, []);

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
    });
    setFormError('');
    setFieldErrors({});
    setNotice('');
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
    if (!editing && !image) {
      setFieldErrors({ image: 'Choose an image to upload.' });
      return;
    }
    setSaving(true);
    setFormError('');
    setFieldErrors({});
    setNotice('');
    const input = {
      title: form.title.trim(),
      caption: form.caption.trim() || null,
      category: form.category.trim() || null,
      is_featured: form.is_featured,
      image,
    };
    try {
      if (editing) {
        await communicationsService.updateGalleryItem(editing.id, input);
        setNotice('Gallery item updated.');
      } else {
        await communicationsService.createGalleryItem(input);
        setNotice('Gallery item added.');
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
      setNotice('Gallery item deleted.');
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
          subtitle="Photos shown on the public website; featured items are highlighted."
        />
        {notice && <Alert variant="success">{notice}</Alert>}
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
            <CardTitle>{editing ? 'Edit gallery item' : 'Add photo'}</CardTitle>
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
              <Input
                label={
                  editing
                    ? 'Replace image (JPG, PNG or WebP, max 5 MB)'
                    : 'Image (JPG, PNG or WebP, max 5 MB)'
                }
                name="image"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                onChange={(e) => setImage(e.target.files?.[0] ?? null)}
                error={fieldErrors.image}
              />
              {editing && (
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
                  {editing ? 'Save changes' : 'Add photo'}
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
            <CardTitle>All photos</CardTitle>
          </CardHeader>
          <CardContent>
            {items === null && !loadError ? (
              <div className="flex items-center gap-3 py-6">
                <Spinner /> <span>Loading gallery…</span>
              </div>
            ) : items !== null && items.length === 0 ? (
              <EmptyState title="No photos yet" description="Add the first photo above." />
            ) : (
              <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                {(items ?? []).map((item) => (
                  <div key={item.id} className="overflow-hidden rounded-lg border">
                    {/* eslint-disable-next-line @next/next/no-img-element */}
                    <img
                      src={item.image_url}
                      alt={item.title}
                      className="h-40 w-full object-cover"
                    />
                    <div className="space-y-1 p-3">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{item.title}</span>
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
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
