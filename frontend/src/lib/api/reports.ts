import { api } from './client';

/**
 * Admin reports (real DB aggregates). Role-scoped server-side:
 * enrollment + admissions for admins/admissions officers, fees for
 * admins/finance officers, attendance for full admins only.
 * Money fields are 2dp strings; format with formatMoney.
 */

interface Envelope {
  success?: boolean;
  message?: string;
  data?: unknown;
}

async function getReport<T>(
  path: string,
  params?: Record<string, unknown>
): Promise<T> {
  const response = await api.get(path, { params });
  const body = response.data as Envelope;
  if (body && body.success === false) {
    throw new Error(body.message || 'Could not load the report.');
  }
  return body?.data as T;
}

/** Download the CSV form of a report (same filters/RBAC as JSON). */
async function downloadCsv(
  path: string,
  filename: string,
  params?: Record<string, unknown>
): Promise<void> {
  const response = await api.get(path, {
    params: { ...params, format: 'csv' },
    responseType: 'blob',
  });
  const url = URL.createObjectURL(response.data as Blob);
  try {
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
  } finally {
    // Delay revoke: revoking synchronously can cancel the
    // download in some browsers before it starts.
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
}

export interface EnrollmentReport {
  total_students: number;
  active_students: number;
  unassigned_active_students: number;
  by_status: Record<string, number>;
  active_by_gender: Record<string, number>;
  by_class: {
    class_id: number;
    class_name: string;
    active_students: number;
    total_students: number;
  }[];
}

export interface FeesReport {
  invoice_count: number;
  total_billed: string;
  total_collected: string;
  total_outstanding: string;
  collection_rate_percent: number | null;
  by_status: {
    status: string;
    invoice_count: number;
    billed: string;
    collected: string;
    outstanding: string;
  }[];
  overdue: { invoice_count: number; outstanding: string };
  successful_payments: {
    payment_count: number;
    gross: string;
    refunded: string;
    net: string;
  };
}

export interface AttendanceReport {
  total_marked: number;
  by_status: Record<string, number>;
  attendance_percentage: number | null;
  by_class: {
    class_id: number | null;
    class_name: string;
    total_marked: number;
    attended: number;
    attendance_percentage: number | null;
  }[];
}

export interface AdmissionsReport {
  total_applications: number;
  funnel: Record<string, number>;
  enrolled: number;
  conversion_rate_percent: number | null;
  by_desired_class: {
    class_id: number | null;
    class_name: string;
    applications: number;
    enrolled: number;
  }[];
}

export interface ReportRange {
  from?: string;
  to?: string;
}

export const reportsService = {
  enrollment: () =>
    getReport<EnrollmentReport>('/admin/reports/enrollment'),
  fees: (range?: ReportRange) =>
    getReport<FeesReport>('/admin/reports/fees', { ...range }),
  attendance: (params?: ReportRange & { term_id?: number }) =>
    getReport<AttendanceReport>('/admin/reports/attendance', { ...params }),
  admissions: (range?: ReportRange) =>
    getReport<AdmissionsReport>('/admin/reports/admissions', { ...range }),

  downloadEnrollmentCsv: () =>
    downloadCsv('/admin/reports/enrollment', 'enrollment-report.csv'),
  downloadFeesCsv: (range?: ReportRange) =>
    downloadCsv('/admin/reports/fees', 'fees-report.csv', { ...range }),
  downloadAttendanceCsv: (params?: ReportRange & { term_id?: number }) =>
    downloadCsv('/admin/reports/attendance', 'attendance-report.csv', {
      ...params,
    }),
  downloadAdmissionsCsv: (range?: ReportRange) =>
    downloadCsv('/admin/reports/admissions', 'admissions-report.csv', {
      ...range,
    }),
};
