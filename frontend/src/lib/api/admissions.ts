import { api, assertUploadSize } from './client';
import type {
  AdmissionSlot,
  Application,
  ApplicationCommunication,
  ApplicationFee,
  ScheduleAssignment,
  SchoolTour,
} from '@/types';

export type FeeGateway = 'paystack' | 'flutterwave';

/** Tracking credentials: application number + token and/or email. */
export interface TrackingCredentials {
  applicationNumber: string;
  applicantEmail?: string;
  trackingToken?: string;
}

function trackingPayload(creds: TrackingCredentials) {
  return {
    application_number: creds.applicationNumber,
    ...(creds.applicantEmail ? { applicant_email: creds.applicantEmail } : {}),
    ...(creds.trackingToken ? { tracking_token: creds.trackingToken } : {}),
  };
}

// ---------------------------------------------------------------------------
// Application-fee checkout retention. Like school-fee payments, the
// idempotency key for a fee checkout is retained in sessionStorage until
// verify resolves it, so re-clicking Pay returns the existing checkout
// instead of creating a second one. The pending-fee marker lets the
// shared /payments/callback page verify an applicant fee payment (the
// applicant has no login) instead of asking them to sign in.
// ---------------------------------------------------------------------------

const FEE_ATTEMPT_KEY = 'application_fee_attempt';
const PENDING_FEE_KEY = 'pending_application_fee';

export interface PendingApplicationFee {
  gateway: FeeGateway;
  reference: string;
  applicationNumber: string;
  applicantEmail?: string;
  trackingToken?: string;
}

function readJson<T>(key: string): T | null {
  if (typeof window === 'undefined') return null;
  try {
    const raw = sessionStorage.getItem(key);
    return raw ? (JSON.parse(raw) as T) : null;
  } catch {
    return null;
  }
}

function writeJson(key: string, value: unknown): void {
  if (typeof window === 'undefined') return;
  try {
    sessionStorage.setItem(key, JSON.stringify(value));
  } catch {
    // Storage unavailable — checkout still works, callback falls back
    // to the tracking page.
  }
}

function feeAttemptKey(applicationNumber: string, gateway: FeeGateway): string {
  const stored = readJson<Record<string, string>>(FEE_ATTEMPT_KEY) ?? {};
  const attemptId = `${gateway}:${applicationNumber}`;
  if (!stored[attemptId]) {
    stored[attemptId] =
      typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID()
        : `fee-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    writeJson(FEE_ATTEMPT_KEY, stored);
  }
  return stored[attemptId];
}

function retireFeeAttempt(applicationNumber: string, gateway: FeeGateway): void {
  const stored = readJson<Record<string, string>>(FEE_ATTEMPT_KEY) ?? {};
  delete stored[`${gateway}:${applicationNumber}`];
  writeJson(FEE_ATTEMPT_KEY, stored);
}

export function readPendingApplicationFee(): PendingApplicationFee | null {
  const pending = readJson<Partial<PendingApplicationFee>>(PENDING_FEE_KEY);
  if (
    pending &&
    (pending.gateway === 'paystack' || pending.gateway === 'flutterwave') &&
    typeof pending.reference === 'string' &&
    typeof pending.applicationNumber === 'string'
  ) {
    return pending as PendingApplicationFee;
  }
  return null;
}

export function clearPendingApplicationFee(): void {
  if (typeof window === 'undefined') return;
  try {
    sessionStorage.removeItem(PENDING_FEE_KEY);
  } catch {
    // Ignore.
  }
}

function downloadBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  // Revoke after the click has been dispatched.
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export interface ApplicationListParams {
  status?: string;
  search?: string;
  class_id?: number;
  fee?: 'paid' | 'unpaid' | 'not_required';
  schedule?: 'scheduled' | 'unscheduled' | 'exam' | 'interview';
  page?: number;
}

export const admissionsService = {
  async submitApplication(data: {
    applicant_name: string;
    applicant_email: string;
    applicant_phone: string;
    child_name: string;
    child_dob: string;
    child_gender: 'male' | 'female';
    desired_class_id?: number;
    desired_class_name?: string;
    applicant_address?: string;
    current_school?: string;
    interested_subject?: string;
  }): Promise<{ success: boolean; data?: Application; message?: string }> {
    const response = await api.post('/admissions/applications', data);
    return response.data;
  },

  /** Class rows + canonical grade ladder for the apply form. */
  async classOptions(): Promise<{
    classes: { id: number; name: string; section: string | null; label: string }[];
    grades: string[];
  }> {
    const response = await api.get('/admissions/class-options');
    return response.data?.data ?? { classes: [], grades: [] };
  },

  /**
   * Tracking requires the application number plus token and/or
   * email — sent in the POST body, never the query string
   * (credentials must not land in logs/history).
   */
  async trackApplication(
    creds: TrackingCredentials
  ): Promise<{ success: boolean; data?: Application; message?: string }> {
    const response = await api.post(
      '/admissions/applications/track',
      trackingPayload(creds)
    );
    return response.data;
  },

  /** Applicant document upload (tracking-credential authenticated). */
  async uploadApplicationDocument(
    creds: TrackingCredentials,
    documentType: string,
    file: File
  ): Promise<void> {
    assertUploadSize(file);
    const form = new FormData();
    const payload = trackingPayload(creds);
    Object.entries(payload).forEach(([key, value]) => {
      if (value) form.append(key, String(value));
    });
    form.append('document_type', documentType);
    form.append('file', file);
    await api.post('/admissions/applications/documents', form);
  },

  /**
   * Start the application-fee checkout. The amount is server-derived
   * from the fee invoice; the client never sends an amount. Returns
   * the gateway authorization URL to redirect to.
   */
  async payApplicationFee(
    creds: TrackingCredentials,
    gateway: FeeGateway
  ): Promise<{ reference: string; authorizationUrl: string; fee: ApplicationFee }> {
    const idempotencyKey = feeAttemptKey(creds.applicationNumber, gateway);
    const response = await api.post(
      '/admissions/applications/fee/pay',
      { ...trackingPayload(creds), gateway },
      { headers: { 'Idempotency-Key': idempotencyKey } }
    );
    const data = response.data?.data;
    if (!data?.authorization_url || !data?.reference) {
      throw new Error('The payment provider did not return a checkout link. Please try again.');
    }
    writeJson(PENDING_FEE_KEY, {
      gateway,
      reference: data.reference,
      applicationNumber: creds.applicationNumber,
      applicantEmail: creds.applicantEmail,
      trackingToken: creds.trackingToken,
    } satisfies PendingApplicationFee);
    return { reference: data.reference, authorizationUrl: data.authorization_url, fee: data.fee };
  },

  async verifyApplicationFee(
    creds: TrackingCredentials,
    gateway: FeeGateway,
    reference: string
  ): Promise<{ paymentStatus: string; fee: ApplicationFee }> {
    const response = await api.post('/admissions/applications/fee/verify', {
      ...trackingPayload(creds),
      gateway,
      reference,
    });
    const data = response.data?.data;
    const paymentStatus: string = data?.payment?.status ?? 'pending';
    if (paymentStatus === 'successful' || paymentStatus === 'failed') {
      retireFeeAttempt(creds.applicationNumber, gateway);
      clearPendingApplicationFee();
    }
    return { paymentStatus, fee: data?.fee };
  },

  /** Download the admission letter (HTML-printable) for the applicant. */
  async downloadLetter(creds: TrackingCredentials): Promise<void> {
    const response = await api.post(
      '/admissions/applications/letter',
      trackingPayload(creds),
      { responseType: 'blob' }
    );
    downloadBlob(response.data as Blob, `admission-letter-${creds.applicationNumber}.html`);
  },

  // ----- Admin queue -----------------------------------------------------

  async listApplications(params: ApplicationListParams = {}): Promise<{
    items: Application[];
    total: number | null;
    currentPage: number | null;
    lastPage: number | null;
  }> {
    const response = await api.get('/admissions/applications', { params });
    const data = response.data?.data;
    if (Array.isArray(data)) {
      return { items: data, total: data.length, currentPage: 1, lastPage: 1 };
    }
    return {
      items: Array.isArray(data?.data) ? data.data : [],
      total: data?.total ?? null,
      currentPage: data?.current_page ?? null,
      lastPage: data?.last_page ?? null,
    };
  },

  async getApplication(id: number): Promise<Application> {
    const response = await api.get(`/admissions/applications/${id}`);
    return response.data?.data as Application;
  },

  async updateApplicationStatus(
    id: number,
    status: Application['status'],
    decisionNotes?: string,
    notify = false
  ): Promise<Application> {
    const response = await api.patch(`/admissions/applications/${id}/status`, {
      status,
      ...(decisionNotes ? { decision_notes: decisionNotes } : {}),
      ...(notify ? { notify: true } : {}),
    });
    return response.data?.data as Application;
  },

  async exportApplicationsCsv(params: Omit<ApplicationListParams, 'page'> = {}): Promise<void> {
    const response = await api.get('/admissions/applications/export', {
      params,
      responseType: 'blob',
    });
    downloadBlob(response.data as Blob, 'admissions-applications.csv');
  },

  async downloadLetterAdmin(id: number, applicationNumber: string): Promise<void> {
    const response = await api.get(`/admissions/applications/${id}/letter`, {
      responseType: 'blob',
    });
    downloadBlob(response.data as Blob, `admission-letter-${applicationNumber}.html`);
  },

  async convertApplication(
    id: number,
    input: { class_id?: number; resend_setup?: boolean; student_email?: string } = {}
  ): Promise<{
    application: Application;
    student: { id: number; admission_number: string; class_id: number | null };
    parent_user: { id: number; email: string; email_verified: boolean } | null;
    already_enrolled: boolean;
    setup_email_sent: boolean;
  }> {
    const response = await api.post(`/admissions/applications/${id}/convert`, input);
    return response.data?.data;
  },

  async messageApplicant(
    id: number,
    input: { template?: 'custom' | 'status_change' | 'decision' | 'schedule'; subject?: string; body?: string }
  ): Promise<ApplicationCommunication> {
    const response = await api.post(`/admissions/applications/${id}/message`, input);
    return response.data?.data as ApplicationCommunication;
  },

  async listCommunications(id: number): Promise<ApplicationCommunication[]> {
    const response = await api.get(`/admissions/applications/${id}/communications`);
    return (response.data?.data ?? []) as ApplicationCommunication[];
  },

  // ----- Scheduling ------------------------------------------------------

  async listSlots(params: { type?: string; status?: string } = {}): Promise<AdmissionSlot[]> {
    const response = await api.get('/admissions/slots', { params });
    return (response.data?.data ?? []) as AdmissionSlot[];
  },

  async createSlot(input: {
    type: 'exam' | 'interview';
    title?: string;
    starts_at: string;
    ends_at?: string;
    venue: string;
    capacity: number;
    notes?: string;
  }): Promise<AdmissionSlot> {
    const response = await api.post('/admissions/slots', input);
    return response.data?.data as AdmissionSlot;
  },

  async updateSlot(
    id: number,
    input: Partial<{
      title: string | null;
      starts_at: string;
      ends_at: string | null;
      venue: string;
      capacity: number;
      notes: string | null;
      status: 'active' | 'cancelled';
    }>
  ): Promise<AdmissionSlot> {
    const response = await api.patch(`/admissions/slots/${id}`, input);
    return response.data?.data as AdmissionSlot;
  },

  async assignToSlot(
    applicationId: number,
    slotId: number,
    notify = true
  ): Promise<{ assignment: ScheduleAssignment; application: Application }> {
    const response = await api.post(`/admissions/applications/${applicationId}/schedule`, {
      slot_id: slotId,
      notify,
    });
    return response.data?.data;
  },

  async updateAssignment(
    assignmentId: number,
    status: ScheduleAssignment['status']
  ): Promise<ScheduleAssignment> {
    const response = await api.patch(`/admissions/schedule-assignments/${assignmentId}`, { status });
    return response.data?.data as ScheduleAssignment;
  },

  async bookTour(data: {
    parent_name: string;
    email: string;
    phone: string;
    preferred_date: string;
    preferred_time?: string;
    notes?: string;
  }): Promise<{ success: boolean; data?: SchoolTour; message?: string }> {
    const response = await api.post('/admissions/tours', data);
    return response.data;
  },
};
