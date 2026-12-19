import { api } from './client';
import type { Invoice, Payment, PaymentGateway } from '@/types';

/**
 * Refunds API, built against the backend contract:
 *
 * Parent:
 *   GET  /parent/refunds            own refunds (incl. admin-initiated)
 *   GET  /parent/refunds/{id}
 *   POST /parent/refunds {payment_id, amount?, reason} + Idempotency-Key
 *        amount omitted = full refundable balance. Pending requests
 *        reserve money, so the cap already excludes other open refunds.
 * Admin (super_admin / school_admin / finance_officer):
 *   GET  /admin/refunds (?status, ?gateway, ?payment_id, paginated)
 *   POST /admin/refunds {payment_id, amount?, reason}  (initiates a
 *        `requested` refund; approval is a separate step)
 *   GET  /admin/refunds/{id}
 *   POST /admin/refunds/{id}/approve | /reject {reason} | /retry | /refresh
 *   POST /admin/refunds/{id}/resolve-mismatch
 *        {action|resolution: accept_gateway_amount|mark_failed|
 *         manual_confirm_processed, proof_confirmed?,
 *         proof_reference?, gateway_amount?} — settle a refund whose
 *        gateway amount differs from the requested amount
 *        (amount_mismatch, incl. post-settlement corrections).
 *        mark_failed/manual confirmation require proof_reference;
 *        manual confirmation is pinned to a known gateway amount.
 *
 * Approve/retry/refresh return 200 with the refund when the gateway
 * accepted or confirmed it, and 502 with the refund's truthful state
 * when the gateway refused or did not respond. This client resolves
 * both as { refund, warning? } so the UI always renders real state.
 *
 * Status truthfulness: `processing` means the gateway accepted the
 * refund but has not confirmed it — the money is NOT back yet. Only
 * `processed` means refunded.
 */

export type RefundStatus =
  | 'requested'
  | 'approved'
  | 'rejected'
  | 'processing'
  | 'processed'
  | 'failed';

export type RefundState = 'partially_refunded' | 'refunded' | null;

/** Payment as serialized by the refunds-aware presenter. */
export interface PaymentWithRefunds extends Payment {
  refunded_amount?: number | string;
  refund_state?: RefundState;
  /** Present when the backend loaded refunds: exact refundable cap. */
  refundable_amount?: number | string;
  reserved_refund_amount?: number | string;
  invoice?: Invoice | null;
}

export interface Refund {
  id: number;
  payment_id: number;
  invoice_id?: number | null;
  /** Null for automatic system refunds (e.g. applicant-fee overpayment). */
  requested_by: number | null;
  amount: number | string;
  currency: string;
  reason: string;
  status: RefundStatus;
  gateway: PaymentGateway;
  gateway_refund_reference?: string | null;
  approved_at?: string | null;
  rejected_at?: string | null;
  rejection_reason?: string | null;
  processed_at?: string | null;
  failure_reason?: string | null;
  /** What the gateway actually refunded, when it reported an amount. */
  gateway_amount?: number | string | null;
  /** PARKED mismatch or post-settlement correction (gateway
   *  confirmed processed at a different total; admin may accept the
   *  gateway amount or dismiss/mark failed with proof). */
  amount_mismatch?: boolean;
  /** Settled refund whose gateway total later changed (correction
   *  or duplicate entry); further refunds block until resolved. */
  post_settlement_correction?: boolean;
  /** A gateway POST may be in flight; manual resolution is blocked. */
  issuance_claim_active?: boolean;
  /** Gateway signalled a different amount but has NOT confirmed
   *  processing — cannot be accepted/settled yet. */
  pending_amount_mismatch?: boolean;
  /**
   * Portion of this refund that decremented the invoice credit
   * (excess/overpayment is refunded first). Null until processed.
   */
  credited_amount?: number | string | null;
  /** How a mismatch was settled: accept_gateway_amount | mark_failed. */
  resolution?: string | null;
  attempts: number;
  created_at?: string;
  updated_at?: string;
  payment?: PaymentWithRefunds | null;
  invoice?: Invoice | null;
  requested_by_user?: {
    id: number;
    name: string;
    email: string;
    role: string;
  } | null;
}

export interface RefundList {
  items: Refund[];
  total: number | null;
  currentPage: number | null;
  lastPage: number | null;
}

export interface RequestRefundInput {
  payment_id: number;
  /** Naira; omit to request the full refundable balance. */
  amount?: number;
  reason: string;
}

export interface AdminRefundParams {
  status?: RefundStatus;
  gateway?: PaymentGateway;
  payment_id?: number;
  page?: number;
  per_page?: number;
}

export interface RefundActionResult {
  refund: Refund;
  /** Gateway refusal / unknown-outcome explanation (HTTP 502 body). */
  warning?: string;
}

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

function toRefundList(data: unknown): RefundList {
  if (Array.isArray(data)) {
    return { items: data as Refund[], total: data.length, currentPage: 1, lastPage: 1 };
  }
  if (data && typeof data === 'object') {
    const paginator = data as {
      data?: unknown;
      total?: number;
      current_page?: number;
      last_page?: number;
    };
    if (Array.isArray(paginator.data)) {
      return {
        items: paginator.data as Refund[],
        total: paginator.total ?? null,
        currentPage: paginator.current_page ?? null,
        lastPage: paginator.last_page ?? null,
      };
    }
  }
  return { items: [], total: null, currentPage: null, lastPage: null };
}

function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `refund-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

/**
 * One key per refund attempt (payment + amount). A retry after a
 * network failure reuses the key so the backend can deduplicate; a
 * definitive HTTP answer retires it. Mirrors payments.ts.
 */
const attemptKeys = new Map<string, string>();

async function createRefund(
  url: string,
  input: RequestRefundInput
): Promise<Refund> {
  const attemptId = `${url}:${input.payment_id}:${
    input.amount === undefined ? 'full' : input.amount.toFixed(2)
  }`;
  let idempotencyKey = attemptKeys.get(attemptId);
  if (!idempotencyKey) {
    idempotencyKey = newIdempotencyKey();
    attemptKeys.set(attemptId, idempotencyKey);
  }

  try {
    const response = await api.post(url, input, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
    attemptKeys.delete(attemptId);
    return unwrapData(
      response.data as Envelope,
      'Could not submit the refund request.'
    ) as Refund;
  } catch (error) {
    if ((error as { response?: unknown })?.response) {
      attemptKeys.delete(attemptId);
    }
    throw error;
  }
}

/**
 * Approve/retry/refresh: a 502 still carries the refund's truthful
 * state (failed / outcome unknown), so resolve it with a warning
 * instead of throwing it away.
 */
async function refundAction(url: string, body?: unknown): Promise<RefundActionResult> {
  try {
    const response = await api.post(url, body ?? {});
    const refund = unwrapData(
      response.data as Envelope,
      'Could not update this refund.'
    ) as Refund;
    return { refund };
  } catch (error) {
    const errorBody = (error as { response?: { data?: Envelope } })?.response?.data;
    const refund = errorBody?.data as Refund | undefined;
    if (refund && typeof refund === 'object' && 'status' in refund) {
      return { refund, warning: errorBody?.message };
    }
    throw error;
  }
}

export const refundsService = {
  // ----- Parent -----------------------------------------------------------

  async getParentRefunds(): Promise<RefundList> {
    const response = await api.get('/parent/refunds');
    return toRefundList(
      unwrapData(response.data as Envelope, 'Could not load your refunds.')
    );
  },

  requestRefund(input: RequestRefundInput): Promise<Refund> {
    return createRefund('/parent/refunds', input);
  },

  // ----- Admin ------------------------------------------------------------

  async getAdminRefunds(params: AdminRefundParams = {}): Promise<RefundList> {
    const response = await api.get('/admin/refunds', { params });
    return toRefundList(
      unwrapData(response.data as Envelope, 'Could not load refunds.')
    );
  },

  initiateRefund(input: RequestRefundInput): Promise<Refund> {
    return createRefund('/admin/refunds', input);
  },

  approveRefund(id: number): Promise<RefundActionResult> {
    return refundAction(`/admin/refunds/${id}/approve`);
  },

  async rejectRefund(id: number, reason: string): Promise<Refund> {
    const response = await api.post(`/admin/refunds/${id}/reject`, { reason });
    return unwrapData(
      response.data as Envelope,
      'Could not reject this refund.'
    ) as Refund;
  },

  retryRefund(id: number): Promise<RefundActionResult> {
    return refundAction(`/admin/refunds/${id}/retry`);
  },

  refreshRefund(id: number): Promise<RefundActionResult> {
    return refundAction(`/admin/refunds/${id}/refresh`);
  },

  /**
   * Settle an amount mismatch. `accept_gateway_amount` records the
   * gateway's amount as the refunded amount (adjusting accounting
   * by the delta for a post-settlement correction); `mark_failed`
   * requires proofConfirmed AND a proofReference (the admin has
   * verified at the gateway that no money was refunded) and
   * releases the reservation.
   * Both `action` (what the backend validates) and `resolution`
   * (the documented contract name) are sent; Laravel validation
   * ignores the extra key.
   */
  async resolveMismatch(
    id: number,
    resolution:
      | 'accept_gateway_amount'
      | 'mark_failed'
      | 'manual_confirm_processed',
    proofConfirmed?: boolean,
    proofReference?: string,
    gatewayAmount?: number,
    expectedGatewayAmount?: number
  ): Promise<Refund> {
    const response = await api.post(`/admin/refunds/${id}/resolve-mismatch`, {
      action: resolution,
      resolution,
      ...(proofConfirmed ? { proof_confirmed: true } : {}),
      ...(proofReference ? { proof_reference: proofReference } : {}),
      ...(gatewayAmount !== undefined ? { gateway_amount: gatewayAmount } : {}),
      // Review CAS for accept: 409 if the gateway total changed
      // after the admin reviewed it.
      ...(expectedGatewayAmount !== undefined
        ? { expected_gateway_amount: expectedGatewayAmount }
        : {}),
    });
    return unwrapData(
      response.data as Envelope,
      'Could not resolve this refund mismatch.'
    ) as Refund;
  },
};

/** Human label + badge variant per refund status. */
export function refundStatusMeta(status: RefundStatus): {
  label: string;
  variant: 'primary' | 'secondary' | 'success' | 'warning' | 'error' | 'neutral';
  hint?: string;
} {
  switch (status) {
    case 'requested':
      return { label: 'Awaiting review', variant: 'warning' };
    case 'approved':
      return {
        label: 'Approved',
        variant: 'primary',
        hint: 'Approved, but not yet confirmed sent to the gateway. The money is not back until this shows Refunded.',
      };
    case 'processing':
      return {
        label: 'Processing',
        variant: 'primary',
        hint: 'Sent to the gateway; not confirmed yet. The money is not back until this shows Refunded.',
      };
    case 'processed':
      return { label: 'Refunded', variant: 'success' };
    case 'rejected':
      return { label: 'Rejected', variant: 'error' };
    case 'failed':
      return { label: 'Failed', variant: 'error' };
  }
}
