import { api } from './client';
import type { Announcement } from './communications';

/**
 * Teacher portal API (role:teacher only, server-scoped to the classes
 * the teacher is form/subject teacher for):
 *
 *   GET   /teacher/me | /teacher/dashboard | /teacher/my-classes
 *   PATCH /teacher/profile            {name?, phone?}
 *   POST  /teacher/password/change    {current_password, password, password_confirmation}
 *   GET   /teacher/classes/{id} | /teacher/classes/{id}/students
 *   GET   /teacher/attendance/roster?class_id=&date=   (Attendance feature)
 *   POST  /teacher/attendance/mark                     (Attendance feature)
 *   GET   /teacher/attendance/summary?class_id=&from=&to=
 *   GET   /teacher/results/options
 *   GET   /teacher/results/grid?class_id=&subject_id=&term_id=
 *   POST  /teacher/results/bulk       (always unpublished; admin publishes)
 *   GET   /teacher/timetable          (own entries, grouped by day)
 *   GET   /teacher/announcements      (all + teachers + own-class audiences)
 *
 * Envelope: {success, data} / {success:false, message}.
 */

export interface TeacherProfile {
  id: number;
  user_id: number;
  name: string | null;
  email: string | null;
  role: string | null;
  phone: string | null;
  qualification: string | null;
  employment_date: string | null;
  status: string | null;
}

export interface TeacherClass {
  id: number;
  name: string;
  section: string | null;
  is_form_class: boolean;
  students_count: number;
  subjects: { id: number; name: string; code: string | null }[];
}

/** Limited student shape — the API never sends parent contact or fee data. */
export interface TeacherStudent {
  id: number;
  name: string;
  first_name: string;
  last_name: string;
  admission_number: string;
  gender: string | null;
  photo_url: string | null;
  class_id: number | null;
  status: string;
}

export type AttendanceStatus = 'present' | 'absent' | 'late' | 'excused';

export interface RosterEntry {
  student_id: number;
  name: string;
  admission_number: string;
  status: AttendanceStatus | null;
}

export interface AttendanceSummaryRow {
  class_id: number;
  class_name: string;
  students_count: number;
  from: string | null;
  to: string | null;
  total_marked: number;
  counts: Record<AttendanceStatus, number>;
  attendance_percentage: number | null;
  days_marked: number;
}

export interface TimetableEntry {
  id: number;
  class_id: number;
  class_name: string | null;
  subject_id: number;
  subject_name: string | null;
  teacher_id: number | null;
  day_of_week: number;
  start_time: string;
  end_time: string;
  room: string | null;
}

export interface TeacherDashboard {
  profile: TeacherProfile;
  classes: TeacherClass[];
  today: {
    date: string;
    day_of_week: number;
    lessons: TimetableEntry[];
    attendance: {
      class_id: number;
      class_name: string;
      date: string;
      marked_count: number;
      students_count: number;
      complete: boolean;
    }[];
  };
}

export interface ResultAssignment {
  subject_id: number;
  subject_name: string;
  subject_code: string | null;
  class_id: number;
  class_name: string | null;
}

export interface ResultTerm {
  id: number;
  name: string;
  academic_session_id: number | null;
  start_date: string | null;
  end_date: string | null;
  is_current: boolean;
}

export interface GridStudent extends TeacherStudent {
  result: {
    id: number;
    score: number | null;
    max_score: number;
    percentage: number | null;
    grade: string | null;
    remarks: string | null;
    published: boolean;
    published_at: string | null;
  } | null;
}

export interface ResultsGrid {
  class: { id: number; name: string };
  subject: { id: number; name: string; code: string | null };
  term: { id: number; name: string; is_current: boolean };
  default_max_score: number;
  students: GridStudent[];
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

export const teacherService = {
  async me(): Promise<TeacherProfile> {
    const response = await api.get('/teacher/me');
    return unwrap(response.data as Envelope, 'Could not load your profile.') as TeacherProfile;
  },

  async updateProfile(input: { name?: string; phone?: string | null }): Promise<TeacherProfile> {
    const response = await api.patch('/teacher/profile', input);
    return unwrap(response.data as Envelope, 'Could not save your profile.') as TeacherProfile;
  },

  async changePassword(input: {
    current_password: string;
    password: string;
    password_confirmation: string;
  }): Promise<void> {
    const response = await api.post('/teacher/password/change', input);
    unwrap(response.data as Envelope, 'Could not change your password.');
  },

  async dashboard(): Promise<TeacherDashboard> {
    const response = await api.get('/teacher/dashboard');
    return unwrap(response.data as Envelope, 'Could not load your dashboard.') as TeacherDashboard;
  },

  async myClasses(): Promise<TeacherClass[]> {
    const response = await api.get('/teacher/my-classes');
    return unwrap(response.data as Envelope, 'Could not load your classes.') as TeacherClass[];
  },

  async classDetail(id: number): Promise<TeacherClass> {
    const response = await api.get(`/teacher/classes/${id}`);
    return unwrap(response.data as Envelope, 'Could not load this class.') as TeacherClass;
  },

  async classStudents(id: number): Promise<TeacherStudent[]> {
    const response = await api.get(`/teacher/classes/${id}/students`);
    return unwrap(response.data as Envelope, 'Could not load students.') as TeacherStudent[];
  },

  async attendanceRoster(
    classId: number,
    date: string
  ): Promise<{ class_id: number; date: string; students: RosterEntry[] }> {
    const response = await api.get('/teacher/attendance/roster', {
      params: { class_id: classId, date },
    });
    return unwrap(response.data as Envelope, 'Could not load the register.') as {
      class_id: number;
      date: string;
      students: RosterEntry[];
    };
  },

  async markAttendance(
    classId: number,
    date: string,
    records: { student_id: number; status: AttendanceStatus }[]
  ): Promise<void> {
    const response = await api.post('/teacher/attendance/mark', {
      class_id: classId,
      date,
      records,
    });
    unwrap(response.data as Envelope, 'Could not save attendance.');
  },

  async attendanceSummary(params?: {
    class_id?: number;
    from?: string;
    to?: string;
  }): Promise<AttendanceSummaryRow[]> {
    const response = await api.get('/teacher/attendance/summary', { params });
    return unwrap(response.data as Envelope, 'Could not load the attendance summary.') as AttendanceSummaryRow[];
  },

  async resultsOptions(): Promise<{ assignments: ResultAssignment[]; terms: ResultTerm[] }> {
    const response = await api.get('/teacher/results/options');
    return unwrap(response.data as Envelope, 'Could not load your subjects.') as {
      assignments: ResultAssignment[];
      terms: ResultTerm[];
    };
  },

  async resultsGrid(classId: number, subjectId: number, termId: number): Promise<ResultsGrid> {
    const response = await api.get('/teacher/results/grid', {
      params: { class_id: classId, subject_id: subjectId, term_id: termId },
    });
    return unwrap(response.data as Envelope, 'Could not load the results grid.') as ResultsGrid;
  },

  async saveResults(input: {
    class_id: number;
    subject_id: number;
    term_id: number;
    max_score: number;
    entries: { student_id: number; score: number; remarks?: string | null }[];
  }): Promise<void> {
    const response = await api.post('/teacher/results/bulk', input);
    unwrap(response.data as Envelope, 'Could not save results.');
  },

  async timetable(): Promise<{
    days: { day_of_week: number; entries: TimetableEntry[] }[];
    entries: TimetableEntry[];
  }> {
    const response = await api.get('/teacher/timetable');
    return unwrap(response.data as Envelope, 'Could not load your timetable.') as {
      days: { day_of_week: number; entries: TimetableEntry[] }[];
      entries: TimetableEntry[];
    };
  },

  async announcements(): Promise<Announcement[]> {
    const response = await api.get('/teacher/announcements');
    return unwrap(response.data as Envelope, 'Could not load announcements.') as Announcement[];
  },
};

export const DAY_NAMES = [
  'Monday',
  'Tuesday',
  'Wednesday',
  'Thursday',
  'Friday',
  'Saturday',
  'Sunday',
];
