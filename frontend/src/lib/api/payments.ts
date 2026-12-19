import { api } from './client';
import type {
  FeeStructure,
  Invoice,
  Payment,
  PaymentGateway,
  Receipt,
  StudentSummary,
} from '@/types';

/**
 * Payments/fees API, built against the backend contract:
 *
 * Admin (super_admin / school_admin / finance_officer):
 *   GET/POST   /admin/fee-structures
 *   GET/PUT/DELETE /admin/fee-structures/{id}   (delete 422 if invoiced)
 *   GET  /admin/invoices (?status, ?student_id, paginated)
 *   POST /admin/invoices {student_id, fee_structure_id?, amount?, due_date?}
 *   GET  /admin/invoices/{id}
 *   GET  /admin/payments (?status, ?gateway, ?flagged=1, paginated)
 *   GET  /admin/payment-reconciliations (?status, paginated) — signed
 *        gateway successes that matched no payment (or a failed one);
 *        money may have moved, manual resolution required.
 *   POST /admin/payment-reconciliations/{id}/resolve
 *        {action: 'credit'|'refund'|'dismiss', reason?} — credit the
 *        linked invoice, create a refund request, or dismiss (reason
 *        required). Returns the updated record; an already-resolved
 *        record may answer 409.
 * Parent:
 *   GET /parent/children, /parent/invoices, /parent/payments, /parent/receipts
 * Payments (parent/admin/finance):
 *   POST /payments/{gateway}/initialize {invoice_id, amount?, email?}
 *        + Idempotency-Key header
 *        -> {success, data:{payment, reference, authorization_url}}
 *   POST /payments/{gateway}/verify {reference}
 *        -> {success, data:{payment, invoice, receipt|null}}
 *
 * List responses follow the existing envelope style; both a plain
 * `data: [...]` array and Laravel's paginated `data: {data: [...], ...}`
 * shape are accepted. Money fields may be strings (decimal columns).
 */

export type { PaymentGateway };

export interface PaginatedList<T> {
  items: T[];
  total: number | null;
  currentPage: number | null;
  lastPage: number | null;
}

export interface InitializePaymentInput {
  invoice_id: number;
  /** Partial payment amount in naira; omit to pay the full balance. */
  amount?: number;
  email?: string;
}

export interface InitializePaymentResult {
  payment: Payment | null;
  reference: string;
  authorization_url: string;
}

export interface VerifyPaymentResult {
  payment: Payment;
  invoice: Invoice | null;
  receipt: Receipt | null;
  /** Server explanation, e.g. an amount/currency mismatch on a 422 verify. */
  message?: string;
}

export interface FeeStructureInput {
  name: string;
  amount: number;
  due_date?: string | null;
  description?: string | null;
  is_recurring?: boolean;
  class_id?: number | null;
  academic_session_id?: number | null;
}

export interface CreateInvoiceInput {
  student_id: number;
  fee_structure_id?: number;
  amount?: number;
  due_date?: string;
}

export interface AdminInvoiceParams {
  status?: Invoice['status'];
  student_id?: number;
  page?: number;
  per_page?: number;
}

export interface AdminPaymentParams {
  status?: Payment['status'];
  gateway?: PaymentGateway;
  /** Only payments with a reconciliation flag (sent as ?flagged=1). */
  flagged?: boolean;
  page?: number;
  per_page?: number;
}

/** One flagged reconciliation record (GET /admin/payment-reconciliations). */
export interface PaymentReconciliation {
  id: number;
  gateway: PaymentGateway | string;
  gateway_reference?: string | null;
  payment_id?: number | null;
  amount?: number | string | null;
  currency?: string | null;
  /** 'flagged' while unresolved; a resolved status after resolve. */
  status: string;
  reason?: string | null;
  payer_email?: string | null;
  /** How it was resolved ('credit' | 'refund' | 'dismiss'), when exposed. */
  resolution?: string | null;
  resolution_reason?: string | null;
  resolved_at?: string | null;
  /** Refund created by a 'refund' resolution, when exposed. */
  refund_id?: number | null;
  /** Gateway entry status behind a refund discrepancy. */
  gateway_status?: string | null;
  /** Signal may re-report weak-identity accounted money. */
  possible_duplicate?: boolean;
  possible_duplicate_of_entry_id?: number | null;
  possible_duplicate_of_refund_id?: number | null;
  /** Already-accounted amount for a possible duplicate. */
  accounted_amount?: number | string | null;
  /** Signal minus accounted: what adjust (delta) would move. */
  delta_amount?: number | string | null;
  payment?: Payment | null;
  created_at?: string;
  updated_at?: string;
}

export type ReconciliationResolveAction =
  | 'credit'
  | 'refund'
  | 'adjust'
  | 'adjust_distinct'
  | 'dismiss';

// ---------------------------------------------------------------------------
// Envelope unwrapping
// ---------------------------------------------------------------------------

interface Envelope {
  success?: boolean;
  message?: string;
  data?: unknown;
}

function unwrapData(body: Envelope, fallbackMessage: string): unknown {
  if (body && body.success === false) {
    throw new Error(body.message || fallbackMessage);
  }
  return body?.data;
}

function toPaginatedList<T>(data: unknown): PaginatedList<T> {
  if (Array.isArray(data)) {
    return { items: data as T[], total: data.length, currentPage: 1, lastPage: 1 };
  }
  if (data && typeof data === 'object') {
    const paginator = data as {
      data?: unknown;
      total?: number;
      current_page?: number;
      last_page?: number;
      meta?: { total?: number; current_page?: number; last_page?: number };
    };
    if (Array.isArray(paginator.data)) {
      return {
        items: paginator.data as T[],
        total: paginator.total ?? paginator.meta?.total ?? null,
        currentPage: paginator.current_page ?? paginator.meta?.current_page ?? null,
        lastPage: paginator.last_page ?? paginator.meta?.last_page ?? null,
      };
    }
  }
  return { items: [], total: null, currentPage: null, lastPage: null };
}

async function getList<T>(
  url: string,
  params: Record<string, unknown> | undefined,
  fallbackMessage: string
): Promise<PaginatedList<T>> {
  const response = await api.get(url, { params });
  return toPaginatedList<T>(unwrapData(response.data as Envelope, fallbackMessage));
}

async function getItem<T>(url: string, fallbackMessage: string): Promise<T> {
  const response = await api.get(url);
  const data = unwrapData(response.data as Envelope, fallbackMessage);
  if (data === null || data === undefined) {
    throw new Error(fallbackMessage);
  }
  return data as T;
}

// ---------------------------------------------------------------------------
// Idempotency keys
//
// One key per payment attempt (gateway + invoice + amount), retained
// until the payment reaches a terminal resolution. In particular the
// key is NOT retired when initialize succeeds: the parent is redirected
// to the gateway, and if they come back and click Pay again for the same
// invoice+amount, the same key must be sent so the backend returns the
// existing checkout instead of creating a second one (multi-checkout is
// how an invoice gets overpaid). The key is retired only when:
//   - verify reports a terminal status (successful / failed), or
//   - initialize gets a definitive HTTP refusal (failure resolution).
// A network failure / timeout retires nothing — the outcome is unknown
// and the retry must reuse the key. Changing amount or gateway is a
// different attempt and naturally gets a different key. Keys persist in
// sessionStorage so they survive the same-tab gateway redirect and a
// page reload, but not a new browser session.
// ---------------------------------------------------------------------------

const ATTEMPT_KEYS_STORAGE = 'payment_attempt_keys';
const attemptKeys = new Map<string, string>();

function loadAttemptKeys(): void {
  if (attemptKeys.size > 0 || typeof window === 'undefined') return;
  try {
    const raw = sessionStorage.getItem(ATTEMPT_KEYS_STORAGE);
    if (!raw) return;
    const parsed = JSON.parse(raw) as Record<string, string>;
    for (const [attemptId, key] of Object.entries(parsed)) {
      if (typeof key === 'string') attemptKeys.set(attemptId, key);
    }
  } catch {
    // Corrupt value — start fresh.
  }
}

function persistAttemptKeys(): void {
  if (typeof window === 'undefined') return;
  try {
    sessionStorage.setItem(
      ATTEMPT_KEYS_STORAGE,
      JSON.stringify(Object.fromEntries(attemptKeys))
    );
  } catch {
    // Storage unavailable — in-memory retention still applies.
  }
}

function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `pay-${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random()
    .toString(36)
    .slice(2)}`;
}

function attemptKeyFor(gateway: PaymentGateway, input: InitializePaymentInput): string {
  const amountPart = input.amount === undefined ? 'full' : input.amount.toFixed(2);
  return `${gateway}:${input.invoice_id}:${amountPart}`;
}

function keyForAttempt(attemptId: string): string {
  loadAttemptKeys();
  let key = attemptKeys.get(attemptId);
  if (!key) {
    key = newIdempotencyKey();
    attemptKeys.set(attemptId, key);
    persistAttemptKeys();
  }
  return key;
}

function retireAttempt(attemptId: string): void {
  loadAttemptKeys();
  if (attemptKeys.delete(attemptId)) persistAttemptKeys();
}

/**
 * Retire every retained attempt for a payment that verify has resolved
 * terminally. The stored amount may differ in form from the initialize
 * amount (e.g. full-balance), so match on gateway + invoice.
 */
function retireAttemptsForPayment(payment: Payment | null | undefined): void {
  if (!payment || payment.invoice_id == null) return;
  if (payment.status !== 'successful' && payment.status !== 'failed') return;
  loadAttemptKeys();
  const prefix = `${payment.gateway}:${payment.invoice_id}:`;
  let changed = false;
  for (const attemptId of [...attemptKeys.keys()]) {
    if (attemptId.startsWith(prefix)) {
      attemptKeys.delete(attemptId);
      changed = true;
    }
  }
  if (changed) persistAttemptKeys();
}

function hasHttpResponse(error: unknown): boolean {
  return !!(error as { response?: unknown })?.response;
}

// ---------------------------------------------------------------------------
// Pending-payment marker (survives the same-tab gateway redirect, so the
// callback page can tell which gateway a reference belongs to when the
// reference itself carries no recognisable prefix).
// ---------------------------------------------------------------------------

const PENDING_PAYMENT_KEY = 'pending_payment';

export interface PendingPayment {
  gateway: PaymentGateway;
  reference: string;
}

export function rememberPendingPayment(pending: PendingPayment): void {
  if (typeof window === 'undefined') return;
  try {
    sessionStorage.setItem(PENDING_PAYMENT_KEY, JSON.stringify(pending));
  } catch {
    // Storage unavailable — the callback falls back to the reference prefix.
  }
}

export function readPendingPayment(): PendingPayment | null {
  if (typeof window === 'undefined') return null;
  try {
    const raw = sessionStorage.getItem(PENDING_PAYMENT_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as Partial<PendingPayment>;
    if (
      (parsed.gateway === 'paystack' || parsed.gateway === 'flutterwave') &&
      typeof parsed.reference === 'string'
    ) {
      return { gateway: parsed.gateway, reference: parsed.reference };
    }
  } catch {
    // Corrupt value — treat as absent.
  }
  return null;
}

export function clearPendingPayment(): void {
  if (typeof window === 'undefined') return;
  try {
    sessionStorage.removeItem(PENDING_PAYMENT_KEY);
  } catch {
    // Ignore.
  }
}

// ---------------------------------------------------------------------------
// Service
// ---------------------------------------------------------------------------

export const paymentsService = {
  // ----- Gateway checkout -------------------------------------------------

  async initialize(
    gateway: PaymentGateway,
    input: InitializePaymentInput
  ): Promise<InitializePaymentResult> {
    const attemptId = attemptKeyFor(gateway, input);
    const idempotencyKey = keyForAttempt(attemptId);

    let response;
    try {
      response = await api.post(`/payments/${gateway}/initialize`, input, {
        headers: { 'Idempotency-Key': idempotencyKey },
      });
    } catch (error) {
      // A definitive HTTP answer ends the attempt; a network failure does
      // not — the retry must reuse the key in case the first request landed.
      if (hasHttpResponse(error)) retireAttempt(attemptId);
      throw error;
    }

    const data = unwrapData(
      response.data as Envelope,
      'Could not start the payment. Please try again.'
    ) as Partial<InitializePaymentResult> | null;

    // The payment object also carries reference/authorization_url aliases.
    const authorizationUrl =
      data?.authorization_url ?? data?.payment?.authorization_url ?? undefined;
    const reference =
      data?.reference ??
      data?.payment?.reference ??
      data?.payment?.gateway_reference ??
      undefined;

    if (!authorizationUrl || !reference) {
      // Definitive (if malformed) answer — retire the key, report honestly.
      retireAttempt(attemptId);
      throw new Error(
        'The payment provider did not return a checkout link. Please try again.'
      );
    }

    // Deliberately retain the idempotency key: this checkout is still
    // unresolved until verify reports a terminal status. Re-clicking
    // Pay for the same invoice+amount must reuse it (see above).
    rememberPendingPayment({ gateway, reference });
    return {
      payment: data?.payment ?? null,
      reference,
      authorization_url: authorizationUrl,
    };
  },

  async verify(
    gateway: PaymentGateway,
    reference: string
  ): Promise<VerifyPaymentResult> {
    let body: Envelope;
    try {
      const response = await api.post(`/payments/${gateway}/verify`, { reference });
      body = response.data as Envelope;
    } catch (error) {
      // Amount/currency mismatch: HTTP 422, success:false, but the body
      // still carries {payment, invoice, receipt:null} with the payment's
      // truthful status. Surface that instead of a generic error.
      const errorBody = (error as { response?: { data?: Envelope } })?.response
        ?.data;
      const errorData = errorBody?.data as
        | Partial<VerifyPaymentResult>
        | null
        | undefined;
      if (!errorData?.payment) throw error;
      retireAttemptsForPayment(errorData.payment);
      return {
        payment: errorData.payment,
        invoice: errorData.invoice ?? null,
        receipt: errorData.receipt ?? null,
        message: errorBody?.message,
      };
    }
    const data = body?.data as Partial<VerifyPaymentResult> | null | undefined;
    // Pending/failed at the gateway: 200 success:true, truthful status,
    // receipt:null. The payment status carries the outcome.
    if (!data?.payment) {
      throw new Error(body?.message || 'Could not verify this payment.');
    }
    retireAttemptsForPayment(data.payment);
    return {
      payment: data.payment,
      invoice: data.invoice ?? null,
      receipt: data.receipt ?? null,
      message: body?.message,
    };
  },

  // ----- Parent -----------------------------------------------------------

  getParentChildren(): Promise<PaginatedList<StudentSummary>> {
    return getList('/parent/children', undefined, 'Could not load your children.');
  },

  getParentInvoices(): Promise<PaginatedList<Invoice>> {
    return getList('/parent/invoices', undefined, 'Could not load your invoices.');
  },

  getParentPayments(): Promise<PaginatedList<Payment>> {
    return getList('/parent/payments', undefined, 'Could not load your payments.');
  },

  getParentReceipts(): Promise<PaginatedList<Receipt>> {
    return getList('/parent/receipts', undefined, 'Could not load your receipts.');
  },

  // ----- Admin: fee structures ---------------------------------------------

  getFeeStructures(): Promise<PaginatedList<FeeStructure>> {
    return getList('/admin/fee-structures', undefined, 'Could not load fee structures.');
  },

  async createFeeStructure(input: FeeStructureInput): Promise<FeeStructure> {
    const response = await api.post('/admin/fee-structures', input);
    return unwrapData(
      response.data as Envelope,
      'Could not create the fee structure.'
    ) as FeeStructure;
  },

  getFeeStructure(id: number): Promise<FeeStructure> {
    return getItem(`/admin/fee-structures/${id}`, 'Could not load that fee structure.');
  },

  async updateFeeStructure(id: number, input: FeeStructureInput): Promise<FeeStructure> {
    const response = await api.put(`/admin/fee-structures/${id}`, input);
    return unwrapData(
      response.data as Envelope,
      'Could not update the fee structure.'
    ) as FeeStructure;
  },

  async deleteFeeStructure(id: number): Promise<void> {
    // Blocked with 422 by the API when invoices reference the structure;
    // the error propagates so the page can show the server's reason.
    const response = await api.delete(`/admin/fee-structures/${id}`);
    unwrapData(response.data as Envelope, 'Could not delete the fee structure.');
  },

  // ----- Admin: invoices & payments ----------------------------------------

  getAdminInvoices(params: AdminInvoiceParams = {}): Promise<PaginatedList<Invoice>> {
    return getList('/admin/invoices', { ...params }, 'Could not load invoices.');
  },

  async createAdminInvoice(input: CreateInvoiceInput): Promise<Invoice> {
    const response = await api.post('/admin/invoices', input);
    return unwrapData(
      response.data as Envelope,
      'Could not create the invoice.'
    ) as Invoice;
  },

  getAdminInvoice(id: number): Promise<Invoice> {
    return getItem(`/admin/invoices/${id}`, 'Could not load that invoice.');
  },

  getAdminPayments(params: AdminPaymentParams = {}): Promise<PaginatedList<Payment>> {
    const { flagged, ...rest } = params;
    return getList(
      '/admin/payments',
      { ...rest, ...(flagged ? { flagged: 1 } : {}) },
      'Could not load payments.'
    );
  },

  getPaymentReconciliations(
    params: { status?: string; page?: number; per_page?: number } = {}
  ): Promise<PaginatedList<PaymentReconciliation>> {
    return getList(
      '/admin/payment-reconciliations',
      { ...params },
      'Could not load payment reconciliations.'
    );
  },

  /**
   * Resolve one flagged reconciliation. `credit` credits the linked
   * invoice, `refund` creates a refund request (money only moves once
   * that refund is approved and confirmed by the gateway), `dismiss`
   * closes it with no credit/refund and requires a reason. An
   * already-resolved record may answer 409 — callers refresh the list.
   */
  async resolvePaymentReconciliation(
    id: number,
    action: ReconciliationResolveAction,
    reason?: string,
    expected?: { amount?: number | string | null; gatewayStatus?: string | null }
  ): Promise<PaymentReconciliation> {
    const trimmed = reason?.trim();
    const response = await api.post(
      `/admin/payment-reconciliations/${id}/resolve`,
      {
        action,
        ...(trimmed ? { reason: trimmed } : {}),
        // Review CAS: abort 409 if a gateway correction changed
        // the record after the admin reviewed it.
        ...(expected?.amount != null
          ? { expected_amount: Number(expected.amount) }
          : {}),
        ...(expected?.gatewayStatus
          ? { expected_gateway_status: expected.gatewayStatus }
          : {}),
      }
    );
    return unwrapData(
      response.data as Envelope,
      'Could not resolve this reconciliation.'
    ) as PaymentReconciliation;
  },
};
