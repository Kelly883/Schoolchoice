// Shared TypeScript types for the School Digital Platform

export interface User {
  id: number;
  name: string;
  email: string;
  role: 'super_admin' | 'school_admin' | 'admissions_officer' | 'finance_officer' | 'teacher' | 'parent' | 'student';
  email_verified_at?: string;
  last_activity_at?: string;
  /** Account status: 'active' | 'disabled' when the API exposes it. */
  status?: string;
}

export interface Student {
  id: number;
  user_id?: number;
  admission_number: string;
  first_name: string;
  last_name: string;
  date_of_birth: string;
  gender: 'male' | 'female';
  class_id?: number;
  parent_id?: number;
  admission_date?: string;
  status: 'active' | 'inactive' | 'graduated' | 'suspended';
  photo_url?: string;
  academic_session_id?: number;
}

export interface Parent {
  id: number;
  user_id?: number;
  phone?: string;
  address?: string;
  occupation?: string;
  children?: Student[];
}

export interface Teacher {
  id: number;
  user_id?: number;
  phone?: string;
  qualification?: string;
  subject_id?: number;
  employment_date?: string;
  status: 'active' | 'inactive';
}

export interface SchoolClass {
  id: number;
  name: string;
  section?: string;
  teacher_id?: number;
  academic_session_id?: number;
  students?: Student[];
}

export interface Subject {
  id: number;
  name: string;
  code?: string;
  class_id?: number;
  teacher_id?: number;
}

export interface AcademicSession {
  id: number;
  name: string;
  start_date: string;
  end_date: string;
  is_current: boolean;
  terms?: Term[];
}

export interface Term {
  id: number;
  academic_session_id: number;
  name: string;
  start_date: string;
  end_date: string;
  is_current: boolean;
}

export type ApplicationStatus =
  | 'pending'
  | 'under_review'
  | 'exam_scheduled'
  | 'interview_scheduled'
  | 'approved'
  | 'rejected'
  | 'waitlisted'
  | 'enrolled';

export interface ApplicationFee {
  required: boolean;
  status: 'not_required' | 'unpaid' | 'partial' | 'paid';
  invoice_id: number | null;
  amount: string | null;
  paid_amount: string | null;
  balance: string | null;
  paid_at: string | null;
}

export interface ScheduleAssignment {
  id: number;
  application_id: number;
  slot_id: number;
  status: 'assigned' | 'completed' | 'no_show' | 'cancelled';
  type: 'exam' | 'interview' | null;
  title: string | null;
  starts_at: string | null;
  ends_at: string | null;
  venue: string | null;
  notes: string | null;
  assigned_at: string | null;
}

export interface AdmissionSlot {
  id: number;
  type: 'exam' | 'interview';
  title: string | null;
  starts_at: string | null;
  ends_at: string | null;
  venue: string;
  capacity: number;
  seats_taken: number;
  seats_available: number;
  status: 'active' | 'cancelled';
  notes: string | null;
  created_at: string | null;
}

export interface ApplicationCommunication {
  id: number;
  application_id: number;
  sent_by: number | null;
  channel: string;
  recipient_email: string;
  subject: string;
  body: string;
  template: string | null;
  status: 'queued' | 'failed';
  created_at: string | null;
}

export interface Application {
  id: number;
  applicant_name: string;
  applicant_email: string;
  applicant_phone: string;
  child_name: string;
  child_dob: string;
  child_gender: 'male' | 'female';
  desired_class_id?: number | null;
  desired_class?: { id: number; name: string; section?: string | null } | null;
  desired_class_name?: string | null;
  applicant_address?: string | null;
  current_school?: string | null;
  interested_subject?: string | null;
  status: ApplicationStatus;
  application_number: string;
  submitted_at?: string;
  reviewed_by?: number;
  reviewed_at?: string;
  decision?: string;
  decision_notes?: string;
  documents?: ApplicationDocument[];
  fee?: ApplicationFee;
  schedule?: ScheduleAssignment[];
  letter_available?: boolean;
  enrolled_student_id?: number | null;
  enrolled_at?: string | null;
  /** Present only in the submit response; shown to the applicant once. */
  tracking_token?: string;
  communications?: ApplicationCommunication[];
}

export interface ApplicationDocument {
  id: number;
  application_id: number;
  document_type: string;
  file_path: string;
  file_name: string;
  file_size?: number;
  mime_type?: string;
  uploaded_at?: string;
  verified_by?: number;
  verified_at?: string;
  verification_status: 'pending' | 'verified' | 'rejected';
}

export interface SchoolTour {
  id: number;
  parent_name: string;
  email: string;
  phone: string;
  preferred_date: string;
  preferred_time?: string;
  status: 'pending' | 'confirmed' | 'completed' | 'cancelled';
  notes?: string;
}

export interface FeeStructure {
  id: number;
  class_id?: number | null;
  academic_session_id?: number | null;
  name: string;
  /** Laravel decimal columns serialise as strings; parse before use. */
  amount: number | string;
  due_date?: string | null;
  description?: string | null;
  is_recurring: boolean;
  /** Number of invoices issued against this structure (delete is blocked above 0). */
  invoices_count?: number;
  created_at?: string;
  updated_at?: string;
}

/** Student summary embedded in invoice responses. */
export interface StudentSummary {
  id: number;
  first_name: string;
  last_name: string;
  /** Full name, when the API provides it. */
  name?: string;
  admission_number?: string | null;
  /** Class summary — object with a name, or a plain label. */
  class?: { id?: number; name: string } | string | null;
}

export interface Invoice {
  id: number;
  student_id: number;
  fee_structure_id?: number | null;
  /** Money fields may arrive as strings (decimal columns). */
  amount: number | string;
  paid_amount: number | string;
  balance: number | string;
  due_date?: string | null;
  /** Backend lifecycle: pending (nothing paid) -> partial -> paid. */
  status: 'pending' | 'partial' | 'paid';
  paid_at?: string | null;
  student?: StudentSummary | null;
  created_at?: string;
  updated_at?: string;
}

export type PaymentGateway = 'paystack' | 'flutterwave';

export interface Payment {
  id: number;
  invoice_id?: number | null;
  amount: number | string;
  currency: string;
  gateway: PaymentGateway;
  gateway_reference?: string | null;
  /** Alias of gateway_reference. */
  reference?: string | null;
  /** Hosted checkout URL, present while the payment is pending. */
  authorization_url?: string | null;
  status: 'pending' | 'successful' | 'failed';
  paid_at?: string | null;
  receipt?: Receipt | null;
  /**
   * Reconciliation flags, exposed by the backend when a payment needs
   * review (gateway amount/currency mismatch, overpayment). Optional:
   * absent on unflagged payments and older API versions.
   */
  flagged?: boolean;
  flagged_at?: string | null;
  /**
   * Amount actually credited to the invoice, when the backend exposes
   * it. May be less than `amount` (the sum taken at the gateway) when
   * the payment overpaid the invoice balance; the excess is
   * `overpayment_amount`. Absent on older API versions — do not infer
   * it from `amount`.
   */
  credited_amount?: number | string | null;
  /** Excess taken beyond the invoice balance; 0/absent when none. */
  overpayment_amount?: number | string | null;
  /** Backend reconciliation flag (e.g. 'overpayment'); null when clean. */
  reconciliation_flag?: string | null;
  /** @deprecated Older name for reconciliation_flag; kept for back-compat. */
  reconciliation_status?: string | null;
  mismatch?:
    | boolean
    | {
        expected_amount?: number | string | null;
        received_amount?: number | string | null;
        expected_currency?: string | null;
        received_currency?: string | null;
      }
    | null;
  created_at?: string;
  updated_at?: string;
}

export interface Receipt {
  id: number;
  payment_id: number;
  receipt_number: string;
  amount: number | string;
  issued_at?: string | null;
  /** Embedded payment (with its reference) and invoice, when provided. */
  payment?: Pick<Payment, 'id' | 'gateway' | 'gateway_reference' | 'reference'> | null;
  invoice?: Pick<Invoice, 'id' | 'student_id' | 'amount' | 'status'> | null;
  created_at?: string;
}

export interface Attendance {
  id: number;
  student_id: number;
  class_id?: number;
  date: string;
  status: 'present' | 'absent' | 'late' | 'excused';
  recorded_by?: number;
  recorded_at?: string;
  term_id?: number;
}

export interface Result {
  id: number;
  student_id: number;
  subject_id: number;
  term_id?: number;
  score?: number;
  grade?: string;
  remarks?: string;
  published_at?: string;
  published_by?: number;
  academic_session_id?: number;
}

export interface Announcement {
  id: number;
  title: string;
  content: string;
  audience: string;
  published_by?: number;
  published_at?: string;
  expires_at?: string;
  is_pinned: boolean;
}

export interface Message {
  id: number;
  sender_id: number;
  recipient_id: number;
  subject?: string;
  body: string;
  read_at?: string;
  parent_id?: number;
}

export interface Event {
  id: number;
  title: string;
  description?: string;
  event_date: string;
  location?: string;
  created_by?: number;
  is_public: boolean;
}

export interface News {
  id: number;
  title: string;
  slug: string;
  content: string;
  excerpt?: string;
  featured_image?: string;
  published_by?: number;
  published_at?: string;
  is_published: boolean;
  category?: string;
}

export interface Gallery {
  id: number;
  title: string;
  image_url: string;
  caption?: string;
  category?: string;
  uploaded_by?: number;
  uploaded_at?: string;
  is_featured: boolean;
}

export interface Document {
  id: number;
  title: string;
  file_path: string;
  file_name: string;
  category?: string;
  uploaded_by?: number;
  uploaded_at?: string;
  access_level: 'public' | 'parents' | 'staff' | 'admin';
}

export interface AuditLog {
  id: number;
  user_id?: number;
  action: string;
  model_type?: string;
  model_id?: number;
  old_values?: Record<string, unknown>;
  new_values?: Record<string, unknown>;
  ip_address?: string;
  user_agent?: string;
}

export interface Notification {
  id: number;
  user_id: number;
  type: string;
  title: string;
  body: string;
  data?: Record<string, unknown>;
  read_at?: string;
  action_url?: string;
}

// API Response types
export interface ApiResponse<T = unknown> {
  success: boolean;
  message?: string;
  data?: T;
  errors?: Record<string, string[]>;
  code?: string;
}

export interface PaginatedResponse<T> {
  success: boolean;
  data: {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}
