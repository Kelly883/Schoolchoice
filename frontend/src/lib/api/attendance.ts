import { api } from './client';
import type { PaginatedList, SchoolClass, Student } from './people';

export type AttendanceStatus = 'present' | 'absent' | 'late' | 'excused';

export const ATTENDANCE_STATUSES: AttendanceStatus[] = [
  'present',
  'absent',
  'late',
  'excused',
];

export interface AttendanceRecord {
  id: number;
  student_id: number;
  class_id: number | null;
  date: string | null;
  status: AttendanceStatus;
  term_id: number | null;
  student?: { id: number; name: string; admission_number: string };
}

export interface RosterEntry {
  student_id: number;
  name: string;
  admission_number: string;
  status: AttendanceStatus | null;
}

export interface Roster {
  class_id: number;
  date: string;
  students: RosterEntry[];
}

export interface ParentAttendance {
  student: Student;
  summary: {
    total_marked: number;
    counts: Record<AttendanceStatus, number>;
    attendance_percentage: number | null;
  };
  records: AttendanceRecord[];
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

export const attendanceService = {
  async listAdmin(params?: {
    class_id?: number;
    student_id?: number;
    date?: string;
    from?: string;
    to?: string;
    status?: string;
    page?: number;
    per_page?: number;
  }): Promise<PaginatedList<AttendanceRecord>> {
    const response = await api.get('/admin/attendance', { params });
    const data = unwrap(response.data as Envelope, 'Could not load attendance.') as {
      data?: AttendanceRecord[];
      total?: number;
      current_page?: number;
      last_page?: number;
    };
    return {
      items: data?.data ?? [],
      total: data?.total ?? null,
      currentPage: data?.current_page ?? null,
      lastPage: data?.last_page ?? null,
    };
  },

  async roster(classId: number, date: string): Promise<Roster> {
    const response = await api.get('/admin/attendance/roster', {
      params: { class_id: classId, date },
    });
    return unwrap(response.data as Envelope, 'Could not load the class register.') as Roster;
  },

  async mark(
    classId: number,
    date: string,
    records: { student_id: number; status: AttendanceStatus }[]
  ): Promise<AttendanceRecord[]> {
    const response = await api.post('/admin/attendance/mark', {
      class_id: classId,
      date,
      records,
    });
    return unwrap(response.data as Envelope, 'Could not save attendance.') as AttendanceRecord[];
  },

  async teacherClasses(): Promise<SchoolClass[]> {
    const response = await api.get('/teacher/classes');
    return unwrap(response.data as Envelope, 'Could not load your classes.') as SchoolClass[];
  },

  async parentAttendance(params?: {
    student_id?: number;
    from?: string;
    to?: string;
  }): Promise<ParentAttendance[]> {
    const response = await api.get('/parent/attendance', { params });
    return unwrap(response.data as Envelope, 'Could not load attendance.') as ParentAttendance[];
  },
};
