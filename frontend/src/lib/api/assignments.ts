import { api, assertUploadSize } from './client';
import {
  cleanListParams,
  toPaginatedList,
  type PaginatedList,
} from './pagination';

/**
 * Assignments API (base /api/v1, envelope {success, data}).
 *
 * Teacher (own assignments only, server-scoped):
 *   GET/POST        /teacher/assignments
 *   GET/PATCH/DELETE /teacher/assignments/{id}
 *   POST            /teacher/assignments/{id}/publish
 *   GET             /teacher/assignments/{id}/submissions
 *                   -> {assignment, submissions[], summary}
 *   POST            /teacher/submissions/{id}/grade {score, feedback}
 * Student:
 *   GET  /student/assignments
 *   GET  /student/assignments/{id}            (includes my_submission)
 *   POST /student/assignments/{id}/submit     (multipart: content, file)
 * Parent (read-only, own children):
 *   GET  /parent/assignments?student_id=
 *   GET  /parent/assignments/{id}?student_id= (includes child_submission)
 * Admin:
 *   GET  /admin/assignments
 *
 * Attachment/submission files are never exposed by public URL: downloads
 * are authenticated blob requests through the api client (same pattern as
 * lib/api/documents.ts). When the payload carries an explicit
 * attachment_url/file_url it is preferred; otherwise the conventional
 * download endpoints below are used.
 */

export type AssignmentStatus = 'draft' | 'published' | 'closed' | string;

export interface Assignment {
  id: number;
  class_id: number | null;
  class_name: string | null;
  subject_id: number | null;
  subject_name: string | null;
  teacher_id: number | null;
  teacher_name?: string | null;
  title: string;
  instructions: string | null;
  due_at: string | null;
  max_score: number | string | null;
  status: AssignmentStatus;
  has_attachment?: boolean;
  attachment_name?: string | null;
  attachment_url?: string | null;
  submissions_count?: number | null;
  created_at?: string | null;
  /** Student detail/list payloads may embed the caller's submission. */
  my_submission?: AssignmentSubmission | null;
  /** Parent detail/list payloads may embed the child's submission. */
  child_submission?: AssignmentSubmission | null;
}

export interface AssignmentSubmission {
  id: number;
  assignment_id: number;
  student_id: number;
  student_name: string | null;
  content: string | null;
  has_file?: boolean;
  file_name?: string | null;
  file_url?: string | null;
  submitted_at: string | null;
  is_late?: boolean;
  score: number | string | null;
  feedback: string | null;
  graded_at: string | null;
}

export interface SubmissionsSummary {
  submitted: number;
  graded: number;
  missing: number;
  average: number | string | null;
}

export interface TeacherSubmissions {
  assignment: Assignment;
  submissions: AssignmentSubmission[];
  summary: SubmissionsSummary;
}

export interface AssignmentInput {
  class_id: number;
  subject_id: number;
  title: string;
  instructions?: string | null;
  due_at?: string | null;
  max_score?: number | null;
}

interface Envelope {
  success?: boolean;
  message?: string;
  data?: unknown;
}

function unwrap(body: Envelope, fallback: string): unknown {
  if (body && body.success === false) {
    throw new Error(body.message || fallback);
  }
  return body?.data;
}

/** Lists may arrive as a bare array, a paginator ({data: []}), or wrapped. */
function asAssignmentList(data: unknown): Assignment[] {
  if (Array.isArray(data)) return data as Assignment[];
  const wrapped = data as
    | { data?: unknown; assignments?: unknown; items?: unknown }
    | null
    | undefined;
  if (Array.isArray(wrapped?.data)) return wrapped.data as Assignment[];
  if (Array.isArray(wrapped?.assignments)) {
    return wrapped.assignments as Assignment[];
  }
  if (Array.isArray(wrapped?.items)) return wrapped.items as Assignment[];
  return [];
}

/**
 * Detail payloads may be the assignment itself (with my_submission /
 * child_submission embedded) or {assignment, my_submission|child_submission}.
 */
function asAssignmentDetail(data: unknown): Assignment {
  const wrapped = data as
    | {
        assignment?: Assignment;
        my_submission?: AssignmentSubmission | null;
        child_submission?: AssignmentSubmission | null;
      }
    | Assignment
    | null
    | undefined;
  if (wrapped && typeof wrapped === 'object' && 'assignment' in wrapped && wrapped.assignment) {
    return {
      ...wrapped.assignment,
      my_submission:
        wrapped.my_submission ?? wrapped.assignment.my_submission ?? null,
      child_submission:
        wrapped.child_submission ?? wrapped.assignment.child_submission ?? null,
    };
  }
  return (wrapped ?? ({} as Assignment)) as Assignment;
}

function toFormData(input: AssignmentInput, file?: File | null): FormData {
  const form = new FormData();
  form.append('class_id', String(input.class_id));
  form.append('subject_id', String(input.subject_id));
  form.append('title', input.title);
  if (input.instructions) form.append('instructions', input.instructions);
  if (input.due_at) form.append('due_at', input.due_at);
  if (input.max_score !== null && input.max_score !== undefined) {
    form.append('max_score', String(input.max_score));
  }
  if (file) form.append('attachment', file);
  return form;
}

/**
 * Authenticated blob download (documents pattern). A payload-provided URL
 * is only fetched through the api client when it is relative or points at
 * the API origin — the bearer token must never be sent to a third-party
 * host; external URLs are opened as plain links instead.
 */
export async function downloadAssignmentFile(
  path: string,
  fallbackName: string,
  providedUrl?: string | null
): Promise<void> {
  if (providedUrl && /^https?:\/\//i.test(providedUrl)) {
    const apiBase = process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api/v1';
    let sameOrigin = false;
    try {
      sameOrigin = new URL(providedUrl).origin === new URL(apiBase).origin;
    } catch {
      sameOrigin = false;
    }
    if (!sameOrigin) {
      window.open(providedUrl, '_blank', 'noopener,noreferrer');
      return;
    }
  }

  let blob: Blob;
  let disposition = '';
  try {
    const response = await api.get(providedUrl || path, {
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
  const fileName = match ? decodeURIComponent(match[1]) : fallbackName;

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

export const assignmentsService = {
  // ---- Teacher ----
  async teacherList(): Promise<Assignment[]> {
    const response = await api.get('/teacher/assignments');
    return asAssignmentList(
      unwrap(response.data as Envelope, 'Could not load assignments.')
    );
  },

  async teacherGet(id: number): Promise<Assignment> {
    const response = await api.get(`/teacher/assignments/${id}`);
    return asAssignmentDetail(
      unwrap(response.data as Envelope, 'Could not load this assignment.')
    );
  },

  async teacherCreate(
    input: AssignmentInput,
    file?: File | null
  ): Promise<Assignment> {
    assertUploadSize(file);
    const response = file
      ? await api.post('/teacher/assignments', toFormData(input, file))
      : await api.post('/teacher/assignments', input);
    return asAssignmentDetail(
      unwrap(response.data as Envelope, 'Could not create the assignment.')
    );
  },

  async teacherUpdate(
    id: number,
    input: AssignmentInput,
    file?: File | null
  ): Promise<Assignment> {
    assertUploadSize(file);
    // PHP does not parse multipart PATCH bodies; send POST + _method
    // override when a file is attached (communications pattern).
    const response = file
      ? await api.post(`/teacher/assignments/${id}`, (() => {
          const form = toFormData(input, file);
          form.append('_method', 'PATCH');
          return form;
        })())
      : await api.patch(`/teacher/assignments/${id}`, input);
    return asAssignmentDetail(
      unwrap(response.data as Envelope, 'Could not save the assignment.')
    );
  },

  async teacherDelete(id: number): Promise<void> {
    const response = await api.delete(`/teacher/assignments/${id}`);
    unwrap(response.data as Envelope, 'Could not delete the assignment.');
  },

  async teacherPublish(id: number): Promise<Assignment> {
    const response = await api.post(`/teacher/assignments/${id}/publish`);
    return asAssignmentDetail(
      unwrap(response.data as Envelope, 'Could not publish the assignment.')
    );
  },

  async teacherSubmissions(id: number): Promise<TeacherSubmissions> {
    const response = await api.get(`/teacher/assignments/${id}/submissions`);
    const data = unwrap(
      response.data as Envelope,
      'Could not load submissions.'
    ) as Partial<TeacherSubmissions> | null;
    return {
      assignment: (data?.assignment ?? ({} as Assignment)) as Assignment,
      submissions: Array.isArray(data?.submissions) ? data.submissions : [],
      summary: {
        submitted: data?.summary?.submitted ?? 0,
        graded: data?.summary?.graded ?? 0,
        missing: data?.summary?.missing ?? 0,
        average: data?.summary?.average ?? null,
      },
    };
  },

  async gradeSubmission(
    submissionId: number,
    input: { score: number; feedback?: string | null }
  ): Promise<AssignmentSubmission> {
    const response = await api.post(
      `/teacher/submissions/${submissionId}/grade`,
      input
    );
    return unwrap(
      response.data as Envelope,
      'Could not save the grade.'
    ) as AssignmentSubmission;
  },

  downloadTeacherAttachment(assignment: Assignment): Promise<void> {
    return downloadAssignmentFile(
      `/teacher/assignments/${assignment.id}/attachment`,
      assignment.attachment_name || 'assignment-attachment',
      assignment.attachment_url
    );
  },

  downloadTeacherSubmissionFile(
    submission: AssignmentSubmission
  ): Promise<void> {
    return downloadAssignmentFile(
      `/teacher/submissions/${submission.id}/file`,
      submission.file_name || 'submission-file',
      submission.file_url
    );
  },

  // ---- Student ----
  async studentList(): Promise<Assignment[]> {
    const response = await api.get('/student/assignments');
    return asAssignmentList(
      unwrap(response.data as Envelope, 'Could not load assignments.')
    );
  },

  async studentGet(id: number): Promise<Assignment> {
    const response = await api.get(`/student/assignments/${id}`);
    return asAssignmentDetail(
      unwrap(response.data as Envelope, 'Could not load this assignment.')
    );
  },

  async studentSubmit(
    id: number,
    input: { content?: string; file?: File | null }
  ): Promise<AssignmentSubmission> {
    assertUploadSize(input.file);
    const form = new FormData();
    if (input.content) form.append('content', input.content);
    if (input.file) form.append('file', input.file);
    const response = await api.post(`/student/assignments/${id}/submit`, form);
    const data = unwrap(
      response.data as Envelope,
      'Could not submit your work.'
    ) as { submission?: AssignmentSubmission } | AssignmentSubmission | null;
    if (data && typeof data === 'object' && 'submission' in data && data.submission) {
      return data.submission;
    }
    return (data ?? ({} as AssignmentSubmission)) as AssignmentSubmission;
  },

  downloadStudentAttachment(assignment: Assignment): Promise<void> {
    return downloadAssignmentFile(
      `/student/assignments/${assignment.id}/attachment`,
      assignment.attachment_name || 'assignment-attachment',
      assignment.attachment_url
    );
  },

  // ---- Parent (read-only) ----
  async parentList(studentId: number): Promise<Assignment[]> {
    const response = await api.get('/parent/assignments', {
      params: { student_id: studentId },
    });
    return asAssignmentList(
      unwrap(response.data as Envelope, 'Could not load assignments.')
    );
  },

  async parentGet(id: number, studentId: number): Promise<Assignment> {
    const response = await api.get(`/parent/assignments/${id}`, {
      params: { student_id: studentId },
    });
    return asAssignmentDetail(
      unwrap(response.data as Envelope, 'Could not load this assignment.')
    );
  },

  downloadParentAttachment(
    assignment: Assignment,
    studentId: number
  ): Promise<void> {
    return downloadAssignmentFile(
      `/parent/assignments/${assignment.id}/attachment?student_id=${studentId}`,
      assignment.attachment_name || 'assignment-attachment',
      assignment.attachment_url
    );
  },

  // ---- Admin ----
  async adminList(params?: {
    class_id?: number;
    subject_id?: number;
    status?: string;
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<Assignment[]> {
    return (await assignmentsService.adminListPage(params)).items;
  },

  async adminListPage(params?: {
    class_id?: number;
    subject_id?: number;
    status?: string;
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<PaginatedList<Assignment>> {
    const response = await api.get('/admin/assignments', {
      params: cleanListParams(params),
    });
    const data = unwrap(response.data as Envelope, 'Could not load assignments.');
    const page = toPaginatedList<Assignment>(data);
    // Wrapped {assignments: [...]} shape has no paginator meta.
    return page.items.length > 0 || Array.isArray(data)
      ? page
      : { ...page, items: asAssignmentList(data) };
  },
};

/** Score display: API decimals may arrive as strings; null renders "—". */
export function formatScore(
  value: number | string | null | undefined
): string {
  if (value === null || value === undefined || value === '') return '—';
  const parsed = typeof value === 'number' ? value : Number(value);
  if (!Number.isFinite(parsed)) return '—';
  return Number.isInteger(parsed) ? String(parsed) : parsed.toFixed(1);
}

export function isAssignmentOverdue(assignment: Assignment): boolean {
  if (!assignment.due_at) return false;
  const due = new Date(assignment.due_at).getTime();
  return Number.isFinite(due) && due < Date.now();
}
