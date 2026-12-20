import { api } from './client';

export interface AdminDashboard {
  total_students: number;
  active_students: number;
  total_teachers: number;
  pending_applications: number;
  /** Unread contact-form enquiries; absent on older backends. */
  new_enquiries?: number;
  /** Wave-2 metrics; each absent on older backends, shown only when present. */
  pending_tours?: number;
  unread_messages?: number;
  upcoming_events_count?: number;
  applications_in_queue?: number;
  /** Decimal strings (or numbers) from the API. */
  outstanding_school_fees?: string | number;
  outstanding_application_fees?: string | number;
  active_teachers?: number;
  /** Decimal strings from the API, e.g. "60000.00". */
  fees_collected: string;
  outstanding_fees: string;
  attendance_today: {
    date: string;
    present: number;
    late: number;
    absent: number;
    total_marked: number;
    /** Null when nothing has been marked today. */
    percentage_present: number | null;
  };
  recent_applications: {
    id: number;
    child_name: string;
    applicant_name: string;
    status: string;
    application_number: string;
    created_at: string;
  }[];
}

export interface ParentDashboardChild {
  id: number;
  first_name: string;
  last_name: string;
  admission_number: string;
  status: string;
  class_id: number | null;
  class_name: string | null;
}

export interface ParentDashboard {
  children_count: number;
  children: ParentDashboardChild[];
  outstanding_balance: string;
  unpaid_invoices_count: number;
  announcements: {
    id: number;
    title: string;
    content: string;
    audience: string;
    is_pinned: boolean;
    published_at: string;
  }[];
  recent_results: {
    id: number;
    student_id: number;
    student_name: string;
    subject_name: string | null;
    score: string | null;
    grade: string | null;
    published_at: string;
  }[];
}

export const dashboardService = {
  async admin(): Promise<AdminDashboard> {
    const { data } = await api.get('/admin/dashboard');
    return data.data as AdminDashboard;
  },

  async parent(): Promise<ParentDashboard> {
    const { data } = await api.get('/parent/dashboard');
    return data.data as ParentDashboard;
  },
};
