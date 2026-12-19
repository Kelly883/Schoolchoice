import { api } from './client';
import type { Announcement } from './communications';
import type { PortalDocument } from './documents';
import type { Assignment } from './assignments';
import { downloadAssignmentFile } from './assignments';

/**
 * Student portal API (role:student only, server-scoped to the signed-in
 * student):
 *
 *   GET   /student/me | /student/dashboard | /student/timetable
 *   GET   /student/attendance | /student/results | /student/announcements
 *   GET   /student/documents | /student/assignments (see assignments.ts)
 *   PATCH /student/profile          {name?, phone?}
 *   POST  /student/password/change  {current_password, password,
 *                                    password_confirmation}
 *
 * Envelope: {success, data} / {success:false, message}. Sub-page payloads
 * are normalised defensively (bare array, paginator, or wrapped object)
 * so a shape variation degrades to an empty state, never a crash.
 */

export interface StudentProfile {
  id: number | null;
  name: string | null;
  email: string | null;
  phone: string | null;
  class_name: string | null;
  admission_number: string | null;
}

export interface StudentTimetableEntry {
  id: number;
  class_id?: number | null;
  class_name?: string | null;
  subject_id?: number | null;
  subject_name: string | null;
  teacher_id?: number | null;
  teacher_name?: string | null;
  /** ISO day of week: 1 = Monday ... 7 = Sunday. */
  day_of_week: number;
  start_time: string;
  end_time: string;
  room: string | null;
}

export interface StudentAttendanceSummary {
  present: number;
  absent: number;
  late: number;
  excused: number;
  total: number;
  percentage: number | null;
}

export interface StudentAttendanceRecord {
  id: number;
  date: string | null;
  status: string;
}

export interface StudentResult {
  id: number;
  subject_name: string | null;
  term_name: string | null;
  score: number | string | null;
  max_score: number | string | null;
  percentage: number | string | null;
  grade: string | null;
  remarks: string | null;
  published_at?: string | null;
}

export interface StudentDashboard {
  student: {
    name: string | null;
    class_name: string | null;
    admission_number: string | null;
  };
  today_timetable: StudentTimetableEntry[];
  attendance: StudentAttendanceSummary;
  recent_results: StudentResult[];
  assignments_due: Assignment[];
  announcements: Announcement[];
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

function asArray<T>(data: unknown, keys: string[] = []): T[] {
  if (Array.isArray(data)) return data as T[];
  const wrapped = data as Record<string, unknown> | null | undefined;
  if (!wrapped || typeof wrapped !== 'object') return [];
  for (const key of ['data', 'items', ...keys]) {
    if (Array.isArray(wrapped[key])) return wrapped[key] as T[];
  }
  return [];
}

function num(value: unknown): number {
  const parsed = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
}

function numOrNull(value: unknown): number | null {
  if (value === null || value === undefined || value === '') return null;
  const parsed = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

type RawRecord = Record<string, unknown>;

function asSummary(raw: unknown): StudentAttendanceSummary {
  const source = (raw ?? {}) as RawRecord;
  const counts = (source.counts ?? {}) as RawRecord;
  const present = num(source.present ?? counts.present);
  const absent = num(source.absent ?? counts.absent);
  const late = num(source.late ?? counts.late);
  const excused = num(source.excused ?? counts.excused);
  const total = num(
    source.total ?? source.total_marked ?? present + absent + late + excused
  );
  const percentage = numOrNull(
    source.percentage ?? source.attendance_percentage
  );
  return {
    present,
    absent,
    late,
    excused,
    total,
    percentage:
      percentage ??
      (total > 0 ? Math.round(((present + late) / total) * 1000) / 10 : null),
  };
}

function asResult(raw: RawRecord): StudentResult {
  const subject = raw.subject as { name?: string } | null | undefined;
  const term = raw.term as { name?: string } | null | undefined;
  return {
    id: num(raw.id),
    subject_name:
      (raw.subject_name as string | null) ?? subject?.name ?? null,
    term_name: (raw.term_name as string | null) ?? term?.name ?? null,
    score: (raw.score as number | string | null) ?? null,
    max_score: (raw.max_score as number | string | null) ?? null,
    percentage: (raw.percentage as number | string | null) ?? null,
    grade: (raw.grade as string | null) ?? null,
    remarks: (raw.remarks as string | null) ?? null,
    published_at: (raw.published_at as string | null) ?? null,
  };
}

function asProfile(data: unknown): StudentProfile {
  const wrapped = (data ?? {}) as RawRecord;
  const source = ((wrapped.student ?? wrapped.profile ?? wrapped) ??
    {}) as RawRecord;
  const cls = source.class as { name?: string } | string | null | undefined;
  const first = source.first_name as string | undefined;
  const last = source.last_name as string | undefined;
  return {
    id: numOrNull(source.id ?? source.student_id),
    name:
      (source.name as string | null) ??
      ([first, last].filter(Boolean).join(' ') || null),
    email: (source.email as string | null) ?? null,
    phone: (source.phone as string | null) ?? null,
    class_name:
      (source.class_name as string | null) ??
      (typeof cls === 'string' ? cls : cls?.name ?? null),
    admission_number: (source.admission_number as string | null) ?? null,
  };
}

export const studentService = {
  async me(): Promise<StudentProfile> {
    const response = await api.get('/student/me');
    return asProfile(unwrap(response.data as Envelope, 'Could not load your profile.'));
  },

  async updateProfile(input: {
    name?: string;
    phone?: string | null;
  }): Promise<StudentProfile> {
    const response = await api.patch('/student/profile', input);
    return asProfile(
      unwrap(response.data as Envelope, 'Could not save your profile.')
    );
  },

  async changePassword(input: {
    current_password: string;
    password: string;
    password_confirmation: string;
  }): Promise<void> {
    const response = await api.post('/student/password/change', input);
    unwrap(response.data as Envelope, 'Could not change your password.');
  },

  async dashboard(): Promise<StudentDashboard> {
    const response = await api.get('/student/dashboard');
    const data = (unwrap(
      response.data as Envelope,
      'Could not load your dashboard.'
    ) ?? {}) as RawRecord;
    const student = (data.student ?? {}) as RawRecord;
    return {
      student: {
        name: (student.name as string | null) ?? null,
        class_name: (student.class_name as string | null) ?? null,
        admission_number:
          (student.admission_number as string | null) ?? null,
      },
      today_timetable: asArray<StudentTimetableEntry>(data.today_timetable),
      attendance: asSummary(data.attendance),
      recent_results: asArray<RawRecord>(data.recent_results).map(asResult),
      assignments_due: asArray<Assignment>(data.assignments_due),
      announcements: asArray<Announcement>(data.announcements),
    };
  },

  async timetable(): Promise<StudentTimetableEntry[]> {
    const response = await api.get('/student/timetable');
    const data = unwrap(
      response.data as Envelope,
      'Could not load your timetable.'
    ) as RawRecord | unknown[];
    const entries = asArray<StudentTimetableEntry>(data, [
      'entries',
      'timetable',
    ]);
    if (entries.length > 0) return entries;
    // Grouped shape: {days: [{day_of_week, entries[]}]}.
    const days = asArray<{ day_of_week?: number; entries?: unknown }>(
      data,
      ['days']
    );
    return days.flatMap((day) =>
      asArray<StudentTimetableEntry>(day.entries).map((entry) => ({
        ...entry,
        day_of_week: entry.day_of_week ?? day.day_of_week ?? 0,
      }))
    );
  },

  async attendance(params?: {
    from?: string;
    to?: string;
  }): Promise<{
    summary: StudentAttendanceSummary;
    records: StudentAttendanceRecord[];
  }> {
    const response = await api.get('/student/attendance', { params });
    const data = unwrap(
      response.data as Envelope,
      'Could not load your attendance.'
    ) as RawRecord | unknown[];
    const records = asArray<StudentAttendanceRecord>(data, ['records']);
    const summarySource = Array.isArray(data)
      ? null
      : ((data as RawRecord).summary ?? data);
    const summary = asSummary(summarySource);
    if (summary.total === 0 && records.length > 0) {
      const counted: StudentAttendanceSummary = {
        present: records.filter((r) => r.status === 'present').length,
        absent: records.filter((r) => r.status === 'absent').length,
        late: records.filter((r) => r.status === 'late').length,
        excused: records.filter((r) => r.status === 'excused').length,
        total: records.length,
        percentage: null,
      };
      counted.percentage =
        Math.round(((counted.present + counted.late) / counted.total) * 1000) /
        10;
      return { summary: counted, records };
    }
    return { summary, records };
  },

  async results(): Promise<{
    results: StudentResult[];
    averagePercentage: number | null;
  }> {
    const response = await api.get('/student/results');
    const data = unwrap(
      response.data as Envelope,
      'Could not load your results.'
    ) as RawRecord | unknown[];
    const results = asArray<RawRecord>(data, ['results']).map(asResult);
    const summary = Array.isArray(data)
      ? null
      : ((data as RawRecord).summary as RawRecord | undefined);
    return {
      results,
      averagePercentage: numOrNull(
        summary?.average_percentage ?? summary?.average
      ),
    };
  },

  async announcements(): Promise<Announcement[]> {
    const response = await api.get('/student/announcements');
    return asArray<Announcement>(
      unwrap(response.data as Envelope, 'Could not load announcements.'),
      ['announcements']
    );
  },

  async documents(): Promise<PortalDocument[]> {
    const response = await api.get('/student/documents');
    return asArray<PortalDocument>(
      unwrap(response.data as Envelope, 'Could not load your documents.'),
      ['documents']
    );
  },

  downloadDocument(doc: PortalDocument): Promise<void> {
    return downloadAssignmentFile(
      `/student/documents/${doc.id}/download`,
      doc.file_name || doc.title || 'document'
    );
  },
};
