'use client';

import {
  useCallback,
  useEffect,
  useRef,
  useState,
  type FormEvent,
} from 'react';
import { ParentLayout } from '@/components/layout';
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
} from '@/components/ui';
import { parseApiError } from '@/lib/api/errors';
import {
  documentsService,
  formatFileSize,
  type PortalDocument,
} from '@/lib/api/documents';
import { paymentsService } from '@/lib/api/payments';
import { formatDate } from '@/lib/utils/money';
import type { StudentSummary } from '@/types';

const PAGE_SIZE = 20;

function ownerLabel(doc: PortalDocument): string {
  if (doc.student) {
    return `${doc.student.first_name} ${doc.student.last_name}`;
  }
  if (doc.application) {
    return `${doc.application.child_name} — application ${doc.application.application_number}`;
  }
  return 'General';
}

export default function ParentDocumentsPage() {
  const [documents, setDocuments] = useState<PortalDocument[] | null>(null);
  const [loadError, setLoadError] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);

  const [children, setChildren] = useState<StudentSummary[]>([]);
  const [studentId, setStudentId] = useState('');
  const [title, setTitle] = useState('');
  const [category, setCategory] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const [uploading, setUploading] = useState(false);
  const [formError, setFormError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [notice, setNotice] = useState('');

  const [downloadingKey, setDownloadingKey] = useState('');
  const [confirmDeleteKey, setConfirmDeleteKey] = useState('');
  const [deletingKey, setDeletingKey] = useState('');
  const [actionError, setActionError] = useState('');

  const load = useCallback(async (targetPage: number) => {
    try {
      const result = await documentsService.getParentDocuments({
        page: targetPage,
        per_page: PAGE_SIZE,
      });
      setDocuments(result.items);
      setLastPage(result.lastPage);
      setTotal(result.total);
      setPage(result.currentPage ?? targetPage);
      setLoadError('');
    } catch (err) {
      setDocuments(null);
      setLoadError(parseApiError(err, 'Could not load your documents.').message);
    }
  }, []);

  useEffect(() => {
    const run = async () => {
      await load(1);
    };
    void run();
    paymentsService
      .getParentChildren()
      .then(({ items }) => {
        setChildren(items);
        if (items.length === 1) setStudentId(String(items[0].id));
      })
      .catch(() => setChildren([]));
  }, [load]);

  const handleUpload = async (event: FormEvent) => {
    event.preventDefault();
    setFormError('');
    setFieldErrors({});
    setNotice('');

    if (!studentId) {
      setFieldErrors({ student_id: 'Choose which child this document is for.' });
      return;
    }
    if (!file) {
      setFieldErrors({ file: 'Choose a file to upload.' });
      return;
    }

    setUploading(true);
    try {
      await documentsService.uploadParentDocument({
        file,
        student_id: Number(studentId),
        title: title.trim() || undefined,
        category: category.trim() || undefined,
      });
      setNotice('Document uploaded.');
      setTitle('');
      setCategory('');
      setFile(null);
      if (fileInputRef.current) fileInputRef.current.value = '';
      await load(1);
    } catch (err) {
      const parsed = parseApiError(err, 'Upload failed. Please try again.');
      setFormError(parsed.message);
      setFieldErrors(parsed.fieldErrors);
    } finally {
      setUploading(false);
    }
  };

  const handleDownload = async (doc: PortalDocument) => {
    const key = `${doc.source}:${doc.id}`;
    setDownloadingKey(key);
    setActionError('');
    try {
      await documentsService.downloadParentDocument(doc);
    } catch (err) {
      setActionError(
        err instanceof Error && err.message
          ? err.message
          : parseApiError(err, 'Download failed.').message
      );
    } finally {
      setDownloadingKey('');
    }
  };

  const handleDelete = async (doc: PortalDocument) => {
    const key = `${doc.source}:${doc.id}`;
    setDeletingKey(key);
    setActionError('');
    try {
      await documentsService.deleteParentDocument(doc);
      setConfirmDeleteKey('');
      setNotice('Document deleted.');
      await load(page);
    } catch (err) {
      setActionError(parseApiError(err, 'Delete failed.').message);
    } finally {
      setDeletingKey('');
    }
  };

  return (
    <ParentLayout>
      <div className="space-y-6">
        <PageHeader
          title="Documents"
          subtitle="Documents for your children and applications, plus general school documents."
        />

        {notice && <Alert variant="success">{notice}</Alert>}
        {actionError && <Alert variant="error">{actionError}</Alert>}

        <Card>
          <CardHeader>
            <CardTitle>Upload a document</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleUpload} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-2">
                <Select
                  label="Child"
                  value={studentId}
                  onChange={(e) => setStudentId(e.target.value)}
                  placeholder="Choose a child"
                  options={children.map((child) => ({
                    value: String(child.id),
                    label:
                      child.name ??
                      `${child.first_name} ${child.last_name}`,
                  }))}
                  error={fieldErrors.student_id}
                  helperText={
                    children.length === 0
                      ? 'No children are linked to your account yet.'
                      : undefined
                  }
                />
                <Input
                  label="Title"
                  value={title}
                  onChange={(e) => setTitle(e.target.value)}
                  placeholder="e.g. Medical report"
                />
                <Input
                  label="Category"
                  value={category}
                  onChange={(e) => setCategory(e.target.value)}
                  placeholder="e.g. medical"
                  error={fieldErrors.category}
                />
                <Input
                  ref={fileInputRef}
                  label="File (PDF, JPG, PNG, DOC or DOCX, max 10 MB)"
                  type="file"
                  accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
                  onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                  error={fieldErrors.file}
                />
              </div>
              <Button type="submit" isLoading={uploading}>
                Upload
              </Button>
            </form>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>
              Your documents{total !== null ? ` (${total})` : ''}
            </CardTitle>
          </CardHeader>
          <CardContent>
            {loadError ? (
              <Alert variant="error">{loadError}</Alert>
            ) : documents === null ? (
              <div className="flex items-center gap-2 py-8">
                <Spinner />
                <span>Loading documents…</span>
              </div>
            ) : documents.length === 0 ? (
              <EmptyState
                title="No documents"
                description="Documents for your children will appear here once available."
              />
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-left text-sm">
                  <thead>
                    <tr>
                      <th className="py-2 pr-4">Document</th>
                      <th className="py-2 pr-4">For</th>
                      <th className="py-2 pr-4">Category</th>
                      <th className="py-2 pr-4">Size</th>
                      <th className="py-2 pr-4">Uploaded</th>
                      <th className="py-2">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {documents.map((doc) => {
                      const key = `${doc.source}:${doc.id}`;
                      return (
                        <tr key={key} className="border-t">
                          <td className="py-2 pr-4">
                            <div>{doc.title}</div>
                            <div className="text-neutral-500">
                              {doc.file_name}
                              {doc.source === 'application_document'
                                ? ' · admissions'
                                : ''}
                            </div>
                          </td>
                          <td className="py-2 pr-4">{ownerLabel(doc)}</td>
                          <td className="py-2 pr-4">{doc.category ?? '—'}</td>
                          <td className="py-2 pr-4">
                            {formatFileSize(doc.file_size)}
                          </td>
                          <td className="py-2 pr-4">
                            {formatDate(doc.uploaded_at ?? doc.created_at)}
                          </td>
                          <td className="py-2">
                            <div className="flex flex-wrap gap-2">
                              <Button
                                size="sm"
                                variant="secondary"
                                isLoading={downloadingKey === key}
                                onClick={() => void handleDownload(doc)}
                              >
                                Download
                              </Button>
                              {doc.can_delete &&
                                (confirmDeleteKey === key ? (
                                  <>
                                    <Button
                                      size="sm"
                                      variant="danger"
                                      isLoading={deletingKey === key}
                                      onClick={() => void handleDelete(doc)}
                                    >
                                      Confirm delete
                                    </Button>
                                    <Button
                                      size="sm"
                                      variant="ghost"
                                      onClick={() => setConfirmDeleteKey('')}
                                    >
                                      Cancel
                                    </Button>
                                  </>
                                ) : (
                                  <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setConfirmDeleteKey(key)}
                                  >
                                    Delete
                                  </Button>
                                ))}
                            </div>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}

            {lastPage !== null && lastPage > 1 && (
              <div className="mt-4 flex items-center gap-3">
                <Button
                  size="sm"
                  variant="secondary"
                  disabled={page <= 1}
                  onClick={() => void load(page - 1)}
                >
                  Previous
                </Button>
                <span>
                  Page {page} of {lastPage}
                </span>
                <Button
                  size="sm"
                  variant="secondary"
                  disabled={page >= lastPage}
                  onClick={() => void load(page + 1)}
                >
                  Next
                </Button>
              </div>
            )}
          </CardContent>
        </Card>
      </div>
    </ParentLayout>
  );
}
