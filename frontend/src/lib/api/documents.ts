import { api, assertUploadSize } from './client';

/**
 * Private documents API. Files are never exposed by URL: downloads are
 * authenticated requests (bearer token attached by the client
 * interceptor) returning a blob.
 *
 * Admin (super_admin / school_admin / admissions_officer):
 *   GET    /admin/documents (?student_id, ?application_id, ?category, paginated)
 *   POST   /admin/documents (multipart: file, title?, category?,
 *                            student_id? | application_id?, access_level?)
 *   GET    /admin/documents/{id}/download
 *   DELETE /admin/documents/{id}
 *   GET    /admin/application-documents/{id}/download
 *   DELETE /admin/application-documents/{id}
 * Parent:
 *   GET    /parent/documents (own children / own applications / general)
 *   POST   /parent/documents (multipart: file, student_id | application_id)
 *   GET    /parent/documents/{id}/download
 *   DELETE /parent/documents/{id} (own uploads only)
 *   GET    /parent/application-documents/{id}/download
 *
 * The list merges portal documents and admissions documents; `source`
 * distinguishes them because their ids come from different tables.
 */

export type DocumentSource = 'document' | 'application_document';

export interface PortalDocument {
  id: number;
  source: DocumentSource;
  title: string;
  file_name: string;
  file_size: number | null;
  mime_type: string | null;
  category: string | null;
  access_level: string;
  student_id: number | null;
  student: {
    id: number;
    first_name: string;
    last_name: string;
    admission_number: string | null;
  } | null;
  application_id: number | null;
  application: {
    id: number;
    application_number: string;
    child_name: string;
  } | null;
  uploaded_by: number | null;
  verification_status?: string;
  can_delete: boolean;
  uploaded_at: string | null;
  created_at: string | null;
}

export interface DocumentList {
  items: PortalDocument[];
  total: number | null;
  currentPage: number | null;
  lastPage: number | null;
}

export interface UploadDocumentInput {
  file: File;
  title?: string;
  category?: string;
  student_id?: number;
  application_id?: number;
  /** Admin only, unlinked general documents: 'private' | 'parents'. */
  access_level?: 'private' | 'parents';
}

interface Envelope {
  success: boolean;
  message?: string;
  data?: unknown;
}

async function listDocuments(
  path: string,
  params?: Record<string, string | number>
): Promise<DocumentList> {
  const response = await api.get(path, { params });
  const body = response.data as Envelope;
  const data = body?.data as
    | {
        data?: PortalDocument[];
        total?: number;
        current_page?: number;
        last_page?: number;
      }
    | PortalDocument[]
    | undefined;

  if (Array.isArray(data)) {
    return { items: data, total: data.length, currentPage: 1, lastPage: 1 };
  }
  return {
    items: data?.data ?? [],
    total: data?.total ?? null,
    currentPage: data?.current_page ?? null,
    lastPage: data?.last_page ?? null,
  };
}

async function uploadDocument(
  path: string,
  input: UploadDocumentInput
): Promise<PortalDocument> {
  assertUploadSize(input.file);
  const form = new FormData();
  form.append('file', input.file);
  if (input.title) form.append('title', input.title);
  if (input.category) form.append('category', input.category);
  if (input.student_id !== undefined) {
    form.append('student_id', String(input.student_id));
  }
  if (input.application_id !== undefined) {
    form.append('application_id', String(input.application_id));
  }
  if (input.access_level) form.append('access_level', input.access_level);

  // Axios leaves the multipart content type (with boundary) to the
  // browser when the body is FormData.
  const response = await api.post(path, form);
  return (response.data as Envelope).data as PortalDocument;
}

function downloadPath(scope: 'admin' | 'parent', doc: PortalDocument): string {
  return doc.source === 'application_document'
    ? `/${scope}/application-documents/${doc.id}/download`
    : `/${scope}/documents/${doc.id}/download`;
}

async function downloadDocument(
  scope: 'admin' | 'parent',
  doc: PortalDocument
): Promise<void> {
  let blob: Blob;
  let disposition = '';
  try {
    const response = await api.get(downloadPath(scope, doc), {
      responseType: 'blob',
    });
    blob = response.data as Blob;
    disposition = String(response.headers['content-disposition'] ?? '');
  } catch (err) {
    // Error responses arrive as a JSON blob; surface their message.
    const data = (err as { response?: { data?: unknown } })?.response?.data;
    if (data instanceof Blob) {
      try {
        const parsed = JSON.parse(await data.text()) as { message?: string };
        if (parsed.message) throw new Error(parsed.message);
      } catch (parseErr) {
        if (parseErr instanceof Error && parseErr.message) throw parseErr;
      }
    }
    throw err;
  }

  const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition);
  const fileName = match ? decodeURIComponent(match[1]) : doc.file_name;

  const url = URL.createObjectURL(blob);
  try {
    const link = document.createElement('a');
    link.href = url;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
  } finally {
    // Delay revoke: revoking synchronously can cancel the
    // download in some browsers before it starts.
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
}

export const documentsService = {
  getAdminDocuments(params?: {
    page?: number;
    per_page?: number;
    student_id?: number;
    application_id?: number;
    category?: string;
  }): Promise<DocumentList> {
    return listDocuments('/admin/documents', params);
  },

  uploadAdminDocument(input: UploadDocumentInput): Promise<PortalDocument> {
    return uploadDocument('/admin/documents', input);
  },

  downloadAdminDocument(doc: PortalDocument): Promise<void> {
    return downloadDocument('admin', doc);
  },

  async deleteAdminDocument(doc: PortalDocument): Promise<void> {
    const path =
      doc.source === 'application_document'
        ? `/admin/application-documents/${doc.id}`
        : `/admin/documents/${doc.id}`;
    await api.delete(path);
  },

  getParentDocuments(params?: {
    page?: number;
    per_page?: number;
    student_id?: number;
    category?: string;
  }): Promise<DocumentList> {
    return listDocuments('/parent/documents', params);
  },

  uploadParentDocument(input: UploadDocumentInput): Promise<PortalDocument> {
    return uploadDocument('/parent/documents', input);
  },

  downloadParentDocument(doc: PortalDocument): Promise<void> {
    return downloadDocument('parent', doc);
  },

  async deleteParentDocument(doc: PortalDocument): Promise<void> {
    await api.delete(`/parent/documents/${doc.id}`);
  },
};

export function formatFileSize(bytes: number | null): string {
  if (bytes === null || bytes === undefined) return '—';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}
