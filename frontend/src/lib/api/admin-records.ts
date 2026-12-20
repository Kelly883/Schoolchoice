import { api } from './client';

/**
 * Admin enquiries + receipts (backend contracts):
 *   GET   /admin/enquiries[?search&status]   GET /admin/enquiries/{id}
 *   PATCH /admin/enquiries/{id} { status: new|read|replied|archived }
 *   GET   /admin/receipts[?search&status]    GET /admin/receipts/{id}
 *
 * Parsed defensively: list envelopes may be `{ data: [...] }` or
 * Laravel-paginated `{ data: { data: [...], meta } }`, and optional
 * fields may be absent. Unknown/absent values render as "—", never
 * invented.
 */

export type EnquiryStatus = 'new' | 'read' | 'replied' | 'archived';

export const ENQUIRY_STATUSES: EnquiryStatus[] = [
  'new',
  'read',
  'replied',
  'archived',
];

export interface AdminEnquiry {
  id: number | string;
  name: string;
  email: string | null;
  phone: string | null;
  subject: string | null;
  message: string;
  status: EnquiryStatus | string;
  source: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface AdminReceipt {
  id: number | string;
  receipt_number: string | null;
  amount: number | string | null;
  currency: string | null;
  status: string | null;
  payment_method: string | null;
  payer_name: string | null;
  student_name: string | null;
  invoice_number: string | null;
  description: string | null;
  issued_at: string | null;
  created_at: string | null;
}

type Row = Record<string, unknown>;

function asRow(value: unknown): Row {
  return value && typeof value === 'object' ? (value as Row) : {};
}

function str(row: Row, ...keys: string[]): string | null {
  for (const key of keys) {
    const value = row[key];
    if (typeof value === 'string' && value.trim()) return value;
    if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  }
  return null;
}

function nestedName(row: Row, key: string): string | null {
  const nested = asRow(row[key]);
  const first = str(nested, 'first_name');
  const last = str(nested, 'last_name');
  if (first || last) return [first, last].filter(Boolean).join(' ');
  return str(nested, 'name', 'full_name');
}

/** Unwrap `{data:[...]}`, `{data:{data:[...]}}` or a bare array. */
function unwrapList(data: unknown): Row[] {
  const root = asRow(data);
  const inner = root.data;
  if (Array.isArray(inner)) return inner.map(asRow);
  const paginated = asRow(inner);
  if (Array.isArray(paginated.data)) return paginated.data.map(asRow);
  if (Array.isArray(data)) return data.map(asRow);
  return [];
}

function unwrapOne(data: unknown): Row {
  const root = asRow(data);
  const inner = asRow(root.data);
  return Object.keys(inner).length > 0 ? inner : root;
}

function toEnquiry(row: Row): AdminEnquiry {
  return {
    id: (row.id as number | string) ?? '',
    name: str(row, 'name', 'sender_name', 'full_name') ?? '—',
    email: str(row, 'email', 'sender_email'),
    phone: str(row, 'phone', 'sender_phone'),
    subject: str(row, 'subject', 'topic'),
    message: str(row, 'message', 'body', 'content') ?? '',
    status: str(row, 'status') ?? 'new',
    source: str(row, 'source', 'type'),
    created_at: str(row, 'created_at', 'submitted_at'),
    updated_at: str(row, 'updated_at'),
  };
}

function toReceipt(row: Row): AdminReceipt {
  const amount = row.amount ?? row.total ?? row.amount_paid;
  return {
    id: (row.id as number | string) ?? '',
    receipt_number: str(row, 'receipt_number', 'reference', 'number'),
    amount:
      typeof amount === 'number' || typeof amount === 'string' ? amount : null,
    currency: str(row, 'currency'),
    status: str(row, 'status'),
    payment_method: str(row, 'payment_method', 'method', 'channel'),
    payer_name:
      str(row, 'payer_name', 'paid_by', 'parent_name') ??
      nestedName(row, 'payer') ??
      nestedName(row, 'parent'),
    student_name: str(row, 'student_name') ?? nestedName(row, 'student'),
    invoice_number:
      str(row, 'invoice_number') ?? str(asRow(row.invoice), 'invoice_number', 'number'),
    description: str(row, 'description', 'narration', 'fee_name'),
    issued_at: str(row, 'issued_at', 'paid_at', 'payment_date'),
    created_at: str(row, 'created_at'),
  };
}

export interface ListFilters {
  search?: string;
  status?: string;
}

function filterParams(filters: ListFilters): Record<string, string> {
  const params: Record<string, string> = { per_page: '100' };
  if (filters.search?.trim()) params.search = filters.search.trim();
  if (filters.status) params.status = filters.status;
  return params;
}

export const enquiriesService = {
  async list(filters: ListFilters = {}): Promise<AdminEnquiry[]> {
    const { data } = await api.get('/admin/enquiries', {
      params: filterParams(filters),
    });
    return unwrapList(data).map(toEnquiry);
  },

  async get(id: number | string): Promise<AdminEnquiry> {
    const { data } = await api.get(`/admin/enquiries/${encodeURIComponent(String(id))}`);
    return toEnquiry(unwrapOne(data));
  },

  async updateStatus(
    id: number | string,
    status: EnquiryStatus
  ): Promise<AdminEnquiry> {
    const { data } = await api.patch(
      `/admin/enquiries/${encodeURIComponent(String(id))}`,
      { status }
    );
    return toEnquiry(unwrapOne(data));
  },
};

export const receiptsService = {
  async list(filters: ListFilters = {}): Promise<AdminReceipt[]> {
    const { data } = await api.get('/admin/receipts', {
      params: filterParams(filters),
    });
    return unwrapList(data).map(toReceipt);
  },

  async get(id: number | string): Promise<AdminReceipt> {
    const { data } = await api.get(`/admin/receipts/${encodeURIComponent(String(id))}`);
    return toReceipt(unwrapOne(data));
  },
};
