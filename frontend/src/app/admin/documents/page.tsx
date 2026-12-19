'use client';

import {
  useCallback,
  useEffect,
  useRef,
  useState,
  type FormEvent,
} from 'react';
import { AdminLayout } from '@/components/layout';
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
import { formatDate } from '@/lib/utils/money';

const PAGE_SIZE = 20;

function ownerLabel(doc: PortalDocument): string {
  if (doc.student) {
    const name = `${doc.student.first_name} ${doc.student.last_name}`;
    return doc.student.admission_number
      ? `${name} (${doc.student.admission_number})`
      : name;
  }
  if (doc.application) {
    return `${doc.application.child_name} — ${doc.application.application_number}`;
  }
  return doc.access_level === 'parents' ? 'All parents' : 'School only';
}

export default function AdminDocumentsPage() {
  const [documents, setDocuments] = useState<PortalDocument[] | null>(null);
  const [loadError, setLoadError] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState<number | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  const [studentFilter, setStudentFilter] = useState('');
  const [applicationFilter, setApplicationFilter] = useState('');

  const [title, setTitle] = useState('');
  const [category, setCategory] = useState('');
  const [studentId, setStudentId] = useState('');
  const [applicationId, setApplicationId] = useState('');
  const [accessLevel, setAccessLevel] = useState<'private' | 'parents'>(
    'private'
  );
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

  const load = useCallback(
    async (targetPage: number, student: string, application: string) => {
      try {
        const result = await documentsService.getAdminDocuments({
          page: targetPage,
          per_page: PAGE_SIZE,
          ...(student ? { student_id: Number(student) } : {}),
          ...(application ? { application_id: Number(application) } : {}),
        });
        setDocuments(result.items);
        setLastPage(result.lastPage);
        setTotal(result.total);
        setPage(result.currentPage ?? targetPage);
        setLoadError('');
      } catch (err) {
        setDocuments(null);
        setLoadError(
          parseApiError(err, 'Could not load documents.').message
        );
      }
    },
    []
  );

  useEffect(() => {
    const run = async () => {
      await load(1, '', '');
    };
    void run();
  }, [load]);

  const handleUpload = async (event: FormEvent) => {
    event.preventDefault();
    setFormError('');
    setFieldErrors({});
    setNotice('');

    if (!file) {
      setFieldErrors({ file: 'Choose a file to upload.' });
      return;
    }
    if (studentId && applicationId) {
      setFormError('Link the document to a student or an application, not both.');
      return;
    }

    setUploading(true);
    try {
      await documentsService.uploadAdminDocument({
        file,
        title: title.trim() || undefined,
        category: category.trim() || undefined,
        student_id: studentId ? Number(studentId) : undefined,
        application_id: applicationId ? Number(applicationId) : undefined,
        access_level: accessLevel,
      });
      setNotice('Document uploaded.');
      setTitle('');
      setCategory('');
      setFile(null);
      if (fileInputRef.current) fileInputRef.current.value = '';
      await load(1, studentFilter, applicationFilter);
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
      await documentsService.downloadAdminDocument(doc);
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
      await documentsService.deleteAdminDocument(doc);
      setConfirmDeleteKey('');
      setNotice('Document deleted.');
      await load(page, studentFilter, applicationFilter);
    } catch (err) {
      setActionError(parseApiError(err, 'Delete failed.').message);
    } finally {
      setDeletingKey('');
    }
  };

  return (
    <AdminLayout>
      <div className="space-y-6">
        <PageHeader
          title="Documents"
          subtitle="Private student and application documents. Files are only available through authenticated download."
        />

        {notice && <Alert variant="success">{notice}</Alert>}
        {actionError && <Alert variant="error">{actionError}</Alert>}

        <Card>
          <CardHeader>
            <CardTitle>Upload document</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleUpload} className="space-y-4">
              {formError && <Alert variant="error">{formError}</Alert>}
              <div className="grid gap-4 md:grid-cols-2">
                <Input
                  label="Title"
                  value={title}
                  onChange={(e) => setTitle(e.target.value)}
                  placeholder="e.g. Report card — Term 1"
                />
                <Input
                  label="Category"
                  value={category}
                  onChange={(e) => setCategory(e.target.value)}
                  placeholder="e.g. report_card"
                  error={fieldErrors.category}
                />
                <Input
                  label="Student ID"
                  type="number"
                  min="1"
                  value={studentId}
                  onChange={(e) => setStudentId(e.target.value)}
                  helperText="Leave blank for a general document."
                  error={fieldErrors.student_id}
                />
                <Input
                  label="Application ID"
                  type="number"
                  min="1"
                  value={applicationId}
                  onChange={(e) => setApplicationId(e.target.value)}
                  helperText="Or link to an admissions application instead."
                  error={fieldErrors.application_id}
                />
                <Select
                  label="Access (general documents only)"
                  value={accessLevel}
                  onChange={(e) =>
                    setAccessLevel(e.target.value as 'private' | 'parents')
                  }
                  options={[
                    { value: 'private', label: 'School only (private)' },
                    { value: 'parents', label: 'All parents' },
                  ]}
                  helperText="Documents linked to a student or application are always private."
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
              All documents{total !== null ? ` (${total})` : ''}
            </CardTitle>
          </CardHeader>
          <CardContent>
            <form
              className="mb-4 flex flex-wrap items-end gap-3"
              onSubmit={(e) => {
                e.preventDefault();
                void load(1, studentFilter, applicationFilter);
              }}
            >
              <Input
                label="Filter by student ID"
                type="number"
                min="1"
                value={studentFilter}
                onChange={(e) => setStudentFilter(e.target.value)}
              />
              <Input
                label="Filter by application ID"
                type="number"
                min="1"
                value={applicationFilter}
                onChange={(e) => setApplicationFilter(e.target.value)}
              />
              <Button type="submit" variant="secondary">
                Filter
              </Button>
            </form>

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
                description="Documents will appear here once uploaded."
              />
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-left text-sm">
                  <thead>
                    <tr>
                      <th className="py-2 pr-4">Document</th>
                      <th className="py-2 pr-4">Belongs to</th>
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
                              {confirmDeleteKey === key ? (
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
                              )}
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
                  onClick={() =>
                    void load(page - 1, studentFilter, applicationFilter)
                  }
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
                  onClick={() =>
                    void load(page + 1, studentFilter, applicationFilter)
                  }
                >
                  Next
                </Button>
              </div>
            )}
          </CardContent>
        </Card>
      </div>
    </AdminLayout>
  );
}
