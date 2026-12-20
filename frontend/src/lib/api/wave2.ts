import { api, assertUploadSize } from './client';
import {
  cleanListParams,
  toPaginatedList,
  type ListParams,
  type PaginatedList,
} from './pagination';

/**
 * Wave-2 backend contracts, coded defensively: every response shape is
 * normalised here so pages never depend on one exact field naming.
 * Unknown/absent fields render as absent — never invented.
 *
 *   GET/PATCH /admin/admissions/tours[/{id}]
 *   GET       /parent/children/{id}/report-card[?term_id=]
 *   GET       /student/report-card[?term_id=]
 *   GET       /parent/receipts/{id}
 *   POST      /admin/invoices/bulk            (dry_run=1 previews)
 *   POST      /admin/classes/{id}/promote/preview
 *   POST      /admin/classes/{id}/promote
 *   POST      /admin/students/import          (multipart, dry_run)
 */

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

type Rec = Record<string, unknown>;

function rec(value: unknown): Rec | null {
  return value && typeof value === 'object' && !Array.isArray(value)
    ? (value as Rec)
    : null;
}

function str(value: unknown): string | null {
  if (typeof value === 'string' && value.trim() !== '') return value;
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  return null;
}

function num(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value;
  if (typeof value === 'string' && value.trim() !== '') {
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : null;
  }
  return null;
}

function firstStr(source: Rec, keys: string[]): string | null {
  for (const key of keys) {
    const value = str(source[key]);
    if (value !== null) return value;
  }
  return null;
}

function firstNum(source: Rec, keys: string[]): number | null {
  for (const key of keys) {
    const value = num(source[key]);
    if (value !== null) return value;
  }
  return null;
}

/** "Ada Lovelace" from name / first_name+last_name shapes. */
function personName(value: unknown): string | null {
  const direct = str(value);
  if (direct) return direct;
  const person = rec(value);
  if (!person) return null;
  const full = firstStr(person, ['name', 'full_name', 'student_name']);
  if (full) return full;
  const parts = [str(person.first_name), str(person.last_name)].filter(Boolean);
  return parts.length > 0 ? parts.join(' ') : null;
}

/** Label from a string or a {name, section} object. */
function labelOf(value: unknown): string | null {
  const direct = str(value);
  if (direct) return direct;
  const obj = rec(value);
  if (!obj) return null;
  const name = firstStr(obj, ['name', 'title', 'label']);
  const section = str(obj.section);
  if (name && section) return `${name} ${section}`;
  return name;
}

// ---------------------------------------------------------------------------
// School tours (admin)
// ---------------------------------------------------------------------------

export type TourStatus = 'pending' | 'confirmed' | 'completed' | 'cancelled' | string;

export interface AdminTour {
  id: number;
  parent_name: string;
  email: string | null;
  phone: string | null;
  preferred_date: string | null;
  preferred_time: string | null;
  status: TourStatus;
  notes: string | null;
  admin_notes: string | null;
  created_at: string | null;
  updated_at: string | null;
}

function toTour(value: unknown): AdminTour | null {
  const row = rec(value);
  if (!row || num(row.id) === null) return null;
  return {
    id: num(row.id) as number,
    parent_name:
      firstStr(row, ['parent_name', 'name', 'applicant_name', 'visitor_name']) ?? '—',
    email: firstStr(row, ['email', 'parent_email']),
    phone: firstStr(row, ['phone', 'parent_phone', 'telephone']),
    preferred_date: firstStr(row, [
      'preferred_date',
      'scheduled_date',
      'tour_date',
      'date',
    ]),
    preferred_time: firstStr(row, [
      'preferred_time',
      'scheduled_time',
      'tour_time',
      'time',
    ]),
    status: firstStr(row, ['status']) ?? 'pending',
    notes: firstStr(row, ['notes', 'message']),
    admin_notes: firstStr(row, ['admin_notes', 'internal_notes']),
    created_at: firstStr(row, ['created_at', 'submitted_at']),
    updated_at: firstStr(row, ['updated_at']),
  };
}

export interface TourListParams extends ListParams {
  status?: string;
}

export interface TourUpdateInput {
  status?: TourStatus;
  preferred_date?: string;
  preferred_time?: string | null;
  notes?: string | null;
  admin_notes?: string | null;
}

export const toursService = {
  async list(
    params: TourListParams = {}
  ): Promise<PaginatedList<AdminTour>> {
    const response = await api.get('/admin/admissions/tours', {
      params: cleanListParams({ per_page: 20, ...params }),
    });
    const page = toPaginatedList<unknown>(
      unwrap(response.data as Envelope, 'Could not load school tours.')
    );
    return {
      ...page,
      items: page.items
        .map(toTour)
        .filter((tour): tour is AdminTour => tour !== null),
    };
  },

  async get(id: number): Promise<AdminTour> {
    const response = await api.get(`/admin/admissions/tours/${id}`);
    const tour = toTour(
      unwrap(response.data as Envelope, 'Could not load this tour.')
    );
    if (!tour) throw new Error('Could not load this tour.');
    return tour;
  },

  async update(id: number, input: TourUpdateInput): Promise<AdminTour> {
    // Send the canonical field names plus common aliases: Laravel
    // validation ignores unknown keys, and this keeps rescheduling
    // working whichever naming the backend settled on.
    const payload: Record<string, unknown> = { ...input };
    if (input.preferred_date) {
      payload.scheduled_date = input.preferred_date;
      payload.tour_date = input.preferred_date;
    }
    if (input.preferred_time !== undefined) {
      payload.scheduled_time = input.preferred_time;
      payload.tour_time = input.preferred_time;
    }
    const response = await api.patch(`/admin/admissions/tours/${id}`, payload);
    const tour = toTour(
      unwrap(response.data as Envelope, 'Could not update this tour.')
    );
    // Some backends answer with only a message; re-read the record.
    return tour ?? toursService.get(id);
  },
};

// ---------------------------------------------------------------------------
// Report card (parent + student)
// ---------------------------------------------------------------------------

export interface ReportCardRow {
  subject: string;
  score: string | null;
  max_score: string | null;
  percentage: string | null;
  grade: string | null;
  remarks: string | null;
  position: string | null;
}

export interface ReportCardTermOption {
  id: number;
  name: string;
}

export interface ReportCard {
  student_name: string | null;
  admission_number: string | null;
  class_name: string | null;
  term_name: string | null;
  session_name: string | null;
  school_name: string | null;
  rows: ReportCardRow[];
  average_percentage: string | null;
  total_score: string | null;
  position: string | null;
  class_size: string | null;
  attendance: string | null;
  class_teacher_comment: string | null;
  principal_comment: string | null;
  /** Terms the API says this card can be viewed for (selector). */
  available_terms: ReportCardTermOption[];
  /** Selected term id, when the API reports one. */
  term_id: number | null;
}

function toReportRow(value: unknown): ReportCardRow | null {
  const row = rec(value);
  if (!row) return null;
  const subject =
    labelOf(row.subject) ??
    firstStr(row, ['subject_name', 'name', 'title']);
  if (!subject) return null;
  return {
    subject,
    score: firstStr(row, ['score', 'total_score', 'marks', 'obtained']),
    max_score: firstStr(row, ['max_score', 'maximum_score', 'total_marks', 'out_of']),
    percentage: firstStr(row, ['percentage', 'percent']),
    grade: firstStr(row, ['grade']),
    remarks: firstStr(row, ['remarks', 'remark', 'comment']),
    position: firstStr(row, ['position', 'subject_position']),
  };
}

function toTermOptions(value: unknown): ReportCardTermOption[] {
  if (!Array.isArray(value)) return [];
  const options: ReportCardTermOption[] = [];
  for (const entry of value) {
    const row = rec(entry);
    if (!row) continue;
    const id = num(row.id ?? row.term_id);
    const name = labelOf(row) ?? firstStr(row, ['term_name']);
    if (id !== null && name) options.push({ id, name });
  }
  return options;
}

export function normaliseReportCard(data: unknown): ReportCard {
  const root = rec(data) ?? {};
  // Some shapes nest the card under `report_card` / `card`.
  const card = rec(root.report_card) ?? rec(root.card) ?? root;
  const student = rec(card.student) ?? {};
  const summary = rec(card.summary) ?? {};
  const comments = rec(card.comments) ?? {};
  const attendance = rec(card.attendance) ?? rec(summary.attendance) ?? {};

  const rawRows =
    card.subjects ?? card.results ?? card.rows ?? card.items ?? card.scores;
  const rows = Array.isArray(rawRows)
    ? rawRows
        .map(toReportRow)
        .filter((row): row is ReportCardRow => row !== null)
    : [];

  const attendanceText =
    firstStr(card, ['attendance_summary']) ??
    firstStr(summary, ['attendance_summary']) ??
    (() => {
      const present = firstNum(attendance, ['present', 'days_present']);
      const total = firstNum(attendance, ['total', 'total_days', 'school_days']);
      const pct = firstStr(attendance, ['percentage', 'attendance_percentage']);
      if (present !== null && total !== null) {
        return `${present} of ${total} days${pct ? ` (${pct}%)` : ''}`;
      }
      return pct ? `${pct}%` : null;
    })();

  return {
    student_name:
      personName(card.student) ??
      firstStr(card, ['student_name']) ??
      personName(student),
    admission_number:
      firstStr(student, ['admission_number']) ??
      firstStr(card, ['admission_number']),
    class_name:
      labelOf(card.class) ??
      labelOf(student.class) ??
      firstStr(card, ['class_name']) ??
      firstStr(student, ['class_name']),
    term_name:
      labelOf(card.term) ?? firstStr(card, ['term_name', 'term']),
    session_name:
      labelOf(card.session) ??
      labelOf(card.academic_session) ??
      firstStr(card, ['session_name', 'academic_session_name']),
    school_name:
      labelOf(card.school) ?? firstStr(card, ['school_name']),
    rows,
    average_percentage:
      firstStr(summary, ['average_percentage', 'average', 'mean_percentage']) ??
      firstStr(card, ['average_percentage', 'average']),
    total_score:
      firstStr(summary, ['total_score', 'total']) ??
      firstStr(card, ['total_score']),
    position:
      firstStr(summary, ['position', 'class_position', 'overall_position']) ??
      firstStr(card, ['position', 'class_position']),
    class_size:
      firstStr(summary, ['class_size', 'students_in_class', 'out_of']) ??
      firstStr(card, ['class_size']),
    attendance: attendanceText,
    class_teacher_comment:
      firstStr(comments, ['class_teacher', 'teacher', 'form_teacher']) ??
      firstStr(card, ['class_teacher_comment', 'teacher_comment', 'form_teacher_comment']),
    principal_comment:
      firstStr(comments, ['principal', 'head_teacher', 'head']) ??
      firstStr(card, ['principal_comment', 'head_teacher_comment']),
    available_terms: toTermOptions(
      card.available_terms ?? card.terms ?? root.available_terms ?? root.terms
    ),
    term_id:
      firstNum(card, ['term_id']) ??
      num(rec(card.term)?.id) ??
      firstNum(root, ['term_id']),
  };
}

export const reportCardService = {
  async parentChild(childId: number, termId?: number): Promise<ReportCard> {
    const response = await api.get(`/parent/children/${childId}/report-card`, {
      params: cleanListParams({ term_id: termId }),
    });
    return normaliseReportCard(
      unwrap(response.data as Envelope, 'Could not load the report card.')
    );
  },

  async student(termId?: number): Promise<ReportCard> {
    const response = await api.get('/student/report-card', {
      params: cleanListParams({ term_id: termId }),
    });
    return normaliseReportCard(
      unwrap(response.data as Envelope, 'Could not load your report card.')
    );
  },
};

// ---------------------------------------------------------------------------
// Printable parent receipt
// ---------------------------------------------------------------------------

export interface PrintableReceipt {
  id: number | null;
  receipt_number: string | null;
  amount: string | null;
  currency: string | null;
  issued_at: string | null;
  student_name: string | null;
  class_name: string | null;
  payer_name: string | null;
  description: string | null;
  invoice_reference: string | null;
  payment_reference: string | null;
  gateway: string | null;
  status: string | null;
  school_name: string | null;
  balance: string | null;
}

export function normaliseReceipt(data: unknown): PrintableReceipt {
  const root = rec(data) ?? {};
  const receipt = rec(root.receipt) ?? root;
  const payment = rec(receipt.payment) ?? {};
  const invoice = rec(receipt.invoice) ?? rec(payment.invoice) ?? {};
  const student = rec(receipt.student) ?? rec(invoice.student) ?? {};
  return {
    id: num(receipt.id),
    receipt_number: firstStr(receipt, ['receipt_number', 'number', 'reference']),
    amount:
      firstStr(receipt, ['amount']) ??
      firstStr(payment, ['amount']),
    currency:
      firstStr(receipt, ['currency']) ?? firstStr(payment, ['currency']),
    issued_at:
      firstStr(receipt, ['issued_at', 'created_at', 'paid_at']) ??
      firstStr(payment, ['paid_at']),
    student_name:
      personName(receipt.student) ??
      personName(invoice.student) ??
      firstStr(receipt, ['student_name']) ??
      firstStr(invoice, ['student_name']),
    class_name:
      labelOf(student.class) ??
      firstStr(student, ['class_name']) ??
      firstStr(receipt, ['class_name']),
    payer_name:
      firstStr(receipt, ['payer_name', 'parent_name', 'paid_by']) ??
      personName(receipt.parent) ??
      personName(receipt.payer),
    description:
      firstStr(receipt, ['description', 'narration']) ??
      labelOf(invoice.fee_structure) ??
      firstStr(invoice, ['description', 'fee_structure_name', 'name']),
    invoice_reference:
      firstStr(invoice, ['invoice_number', 'reference', 'number']) ??
      (num(invoice.id) !== null ? `#${num(invoice.id)}` : null),
    payment_reference:
      firstStr(payment, ['gateway_reference', 'reference']) ??
      firstStr(receipt, ['payment_reference', 'gateway_reference']),
    gateway: firstStr(payment, ['gateway']) ?? firstStr(receipt, ['gateway']),
    status:
      firstStr(receipt, ['status']) ?? firstStr(payment, ['status']),
    school_name: labelOf(receipt.school) ?? firstStr(receipt, ['school_name']),
    balance: firstStr(invoice, ['balance']) ?? firstStr(receipt, ['balance']),
  };
}

export const parentReceiptService = {
  async get(id: number): Promise<PrintableReceipt> {
    const response = await api.get(`/parent/receipts/${id}`);
    return normaliseReceipt(
      unwrap(response.data as Envelope, 'Could not load this receipt.')
    );
  },
};

// ---------------------------------------------------------------------------
// Bulk invoices / class promotion / student CSV import
// ---------------------------------------------------------------------------

export interface BulkInvoiceResult {
  created: number | null;
  skipped: number | null;
  total: number | null;
  /** Per-student detail lines, when the API returns them. */
  details: { label: string; status: string | null; reason: string | null }[];
  message: string | null;
}

function countOf(source: Rec, keys: string[]): number | null {
  for (const key of keys) {
    const value = source[key];
    if (Array.isArray(value)) return value.length;
    const parsed = num(value);
    if (parsed !== null) return parsed;
  }
  return null;
}

function detailLines(value: unknown): BulkInvoiceResult['details'] {
  if (!Array.isArray(value)) return [];
  const lines: BulkInvoiceResult['details'] = [];
  for (const entry of value) {
    const row = rec(entry);
    if (!row) continue;
    const label =
      personName(row.student) ??
      firstStr(row, ['student_name', 'name', 'admission_number']) ??
      (num(row.student_id) !== null ? `Student #${num(row.student_id)}` : null);
    if (!label) continue;
    lines.push({
      label,
      status: firstStr(row, ['status', 'result', 'action']),
      reason: firstStr(row, ['reason', 'message', 'error']),
    });
  }
  return lines;
}

export function normaliseBulkResult(data: unknown, message?: string): BulkInvoiceResult {
  const root = rec(data) ?? {};
  const details = [
    ...detailLines(root.invoices),
    ...detailLines(root.created_invoices),
    ...detailLines(root.skipped_students),
    ...detailLines(root.skipped_details),
    ...detailLines(root.details),
    ...detailLines(root.results),
  ];
  return {
    created: countOf(root, ['created', 'created_count', 'invoices_created', 'created_invoices']),
    skipped: countOf(root, ['skipped', 'skipped_count', 'skipped_students']),
    total: countOf(root, ['total', 'total_students', 'eligible', 'students_count']),
    details,
    message: message ?? firstStr(root, ['message']),
  };
}

export const bulkInvoiceService = {
  /**
   * Issue one fee structure to every student in a class.
   * `dryRun` previews (created/skipped counts) without writing.
   */
  async create(input: {
    class_id: number;
    fee_structure_id: number;
    due_date?: string;
    dry_run?: boolean;
  }): Promise<BulkInvoiceResult> {
    const response = await api.post('/admin/invoices/bulk', {
      class_id: input.class_id,
      fee_structure_id: input.fee_structure_id,
      ...(input.due_date ? { due_date: input.due_date } : {}),
      ...(input.dry_run ? { dry_run: true, preview: true } : {}),
    });
    const body = response.data as Envelope;
    return normaliseBulkResult(
      unwrap(body, 'Could not create the bulk invoices.'),
      body?.message
    );
  },
};

export interface PromotionPreview {
  eligible: number | null;
  skipped: number | null;
  total: number | null;
  students: { id: number | null; name: string; status: string | null; reason: string | null }[];
  message: string | null;
}

export function normalisePromotion(data: unknown, message?: string): PromotionPreview {
  const root = rec(data) ?? {};
  const rawStudents =
    root.students ?? root.eligible_students ?? root.promoted ?? root.results ?? root.details;
  const students: PromotionPreview['students'] = [];
  if (Array.isArray(rawStudents)) {
    for (const entry of rawStudents) {
      const row = rec(entry);
      if (!row) continue;
      const name =
        personName(row.student) ??
        personName(row) ??
        firstStr(row, ['student_name']) ??
        (num(row.student_id ?? row.id) !== null
          ? `Student #${num(row.student_id ?? row.id)}`
          : null);
      if (!name) continue;
      students.push({
        id: num(row.student_id ?? row.id),
        name,
        status: firstStr(row, ['status', 'result', 'action']),
        reason: firstStr(row, ['reason', 'message', 'error']),
      });
    }
  }
  return {
    eligible: countOf(root, [
      'eligible',
      'eligible_count',
      'promoted',
      'promoted_count',
      'will_promote',
      'count',
    ]),
    skipped: countOf(root, ['skipped', 'skipped_count', 'ineligible', 'ineligible_count']),
    total: countOf(root, ['total', 'total_students', 'students_count']),
    students,
    message: message ?? firstStr(root, ['message']),
  };
}

export const promotionService = {
  async preview(
    classId: number,
    targetClassId: number
  ): Promise<PromotionPreview> {
    const response = await api.post(`/admin/classes/${classId}/promote/preview`, {
      target_class_id: targetClassId,
      to_class_id: targetClassId,
      destination_class_id: targetClassId,
    });
    const body = response.data as Envelope;
    return normalisePromotion(
      unwrap(body, 'Could not preview the promotion.'),
      body?.message
    );
  },

  async promote(
    classId: number,
    targetClassId: number
  ): Promise<PromotionPreview> {
    const response = await api.post(`/admin/classes/${classId}/promote`, {
      target_class_id: targetClassId,
      to_class_id: targetClassId,
      destination_class_id: targetClassId,
    });
    const body = response.data as Envelope;
    return normalisePromotion(
      unwrap(body, 'Could not promote the class.'),
      body?.message
    );
  },
};

export interface StudentImportResult {
  created: number | null;
  updated: number | null;
  skipped: number | null;
  total: number | null;
  dry_run: boolean;
  rowErrors: { row: string; messages: string[] }[];
  message: string | null;
}

export function normaliseImportResult(
  data: unknown,
  dryRun: boolean,
  message?: string
): StudentImportResult {
  const root = rec(data) ?? {};
  const rowErrors: StudentImportResult['rowErrors'] = [];
  const rawErrors = root.errors ?? root.row_errors ?? root.failures ?? root.failed_rows;
  if (Array.isArray(rawErrors)) {
    for (const entry of rawErrors) {
      const row = rec(entry);
      if (typeof entry === 'string') {
        rowErrors.push({ row: '—', messages: [entry] });
        continue;
      }
      if (!row) continue;
      const messages: string[] = [];
      const collect = (value: unknown) => {
        if (typeof value === 'string' && value.trim()) messages.push(value);
        else if (Array.isArray(value)) value.forEach(collect);
        else if (rec(value)) Object.values(rec(value) as Rec).forEach(collect);
      };
      collect(row.errors ?? row.messages ?? row.message ?? row.error ?? row.reason);
      rowErrors.push({
        row: firstStr(row, ['row', 'line', 'row_number']) ?? '—',
        messages: messages.length > 0 ? messages : ['Could not import this row.'],
      });
    }
  } else if (rec(rawErrors)) {
    // { "2": ["..."], "5": ["..."] } keyed by row number.
    for (const [row, value] of Object.entries(rec(rawErrors) as Rec)) {
      const messages = Array.isArray(value)
        ? value.filter((v): v is string => typeof v === 'string')
        : typeof value === 'string'
          ? [value]
          : [];
      rowErrors.push({ row, messages });
    }
  }
  return {
    created: countOf(root, ['created', 'created_count', 'imported', 'imported_count']),
    updated: countOf(root, ['updated', 'updated_count']),
    skipped: countOf(root, ['skipped', 'skipped_count', 'failed', 'failed_count']),
    total: countOf(root, ['total', 'total_rows', 'rows', 'processed']),
    dry_run: root.dry_run === true || dryRun,
    rowErrors,
    message: message ?? firstStr(root, ['message']),
  };
}

export const studentImportService = {
  /**
   * Import students from CSV. Always preview with `dryRun` first;
   * the same file is then re-sent without it to commit.
   */
  async importCsv(
    file: File,
    options: { dryRun?: boolean; classId?: number } = {}
  ): Promise<StudentImportResult> {
    assertUploadSize(file);
    const form = new FormData();
    form.append('file', file);
    if (options.dryRun) {
      form.append('dry_run', '1');
      form.append('preview', '1');
    }
    if (options.classId) form.append('class_id', String(options.classId));
    try {
      const response = await api.post('/admin/students/import', form);
      const body = response.data as Envelope;
      return normaliseImportResult(
        unwrap(body, 'Could not import the students.'),
        Boolean(options.dryRun),
        body?.message
      );
    } catch (error) {
      // A 422 from a dry run often carries the row errors in the
      // envelope rather than a success payload — surface them as a
      // result instead of a bare failure when they are present.
      const err = error as {
        response?: { status?: number; data?: Envelope & Rec };
      };
      const body = err.response?.data;
      if (body && (err.response?.status === 422 || body.success === false)) {
        const data = rec(body.data) ?? body;
        const result = normaliseImportResult(
          data,
          Boolean(options.dryRun),
          body.message
        );
        if (result.rowErrors.length > 0) return result;
      }
      throw error;
    }
  },
};
