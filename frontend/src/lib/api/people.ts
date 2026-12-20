import { api } from './client';

/**
 * People/structure API (portal domain A). Admin endpoints require
 * super_admin/school_admin. Responses use the {success, data}
 * envelope; paginated lists arrive as data: {data: [...], total,
 * current_page, last_page}.
 */

export interface PaginatedList<T> {
  items: T[];
  total: number | null;
  currentPage: number | null;
  lastPage: number | null;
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

function toPaginatedList<T>(data: unknown): PaginatedList<T> {
  if (Array.isArray(data)) {
    return { items: data as T[], total: data.length, currentPage: 1, lastPage: 1 };
  }
  if (data && typeof data === 'object') {
    const p = data as {
      data?: unknown;
      total?: number;
      current_page?: number;
      last_page?: number;
    };
    if (Array.isArray(p.data)) {
      return {
        items: p.data as T[],
        total: p.total ?? null,
        currentPage: p.current_page ?? null,
        lastPage: p.last_page ?? null,
      };
    }
  }
  return { items: [], total: null, currentPage: null, lastPage: null };
}

async function getList<T>(url: string, params?: Record<string, unknown>): Promise<PaginatedList<T>> {
  const response = await api.get(url, { params });
  return toPaginatedList<T>(unwrap(response.data as Envelope, 'Could not load records.'));
}

async function getItem<T>(url: string, params?: Record<string, unknown>): Promise<T> {
  const response = await api.get(url, { params });
  return unwrap(response.data as Envelope, 'Could not load record.') as T;
}

async function send<T>(
  method: 'post' | 'put' | 'patch',
  url: string,
  payload?: unknown
): Promise<T> {
  const response = await api[method](url, payload);
  return unwrap(response.data as Envelope, 'Could not save.') as T;
}

async function remove(url: string): Promise<void> {
  const response = await api.delete(url);
  unwrap(response.data as Envelope, 'Could not delete.');
}

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------

export interface SchoolClass {
  id: number;
  name: string;
  section: string | null;
  teacher_id: number | null;
  academic_session_id: number | null;
  students_count?: number;
  teacher?: { id: number; name: string | null; email: string | null } | null;
  academic_session?: AcademicSession | null;
}

export interface Student {
  id: number;
  /**
   * Linked login account fields. The student payload itself carries
   * no user_id; the parent's login id/status arrive as
   * parent.user_id / parent.user_status (parent.id is the parent
   * profile id, not a user id).
   */
  user_id?: number | null;
  user?: { id: number; name: string; email: string; status?: string | null } | null;
  user_status?: string | null;
  account_status?: string | null;
  disabled_at?: string | null;
  admission_number: string;
  first_name: string;
  last_name: string;
  name: string;
  date_of_birth: string | null;
  gender: string;
  class_id: number | null;
  parent_id: number | null;
  admission_date: string | null;
  status: string;
  class?: SchoolClass | null;
  parent?: {
    id: number;
    /** Parent's login user id (see Student.user_id note). */
    user_id?: number | null;
    user_status?: string | null;
    account_status?: string | null;
    disabled_at?: string | null;
    name: string | null;
    email: string | null;
    phone: string | null;
  } | null;
}

export interface Teacher {
  id: number;
  user_id: number | null;
  /**
   * Login-account status ('active' | 'disabled') from user_status.
   * NOTE: `status` below is the teacher PROFILE status
   * (active/inactive/on_leave), not the account status.
   */
  user_status?: string | null;
  account_status?: string | null;
  disabled_at?: string | null;
  user?: { id: number; status?: string | null } | null;
  name: string | null;
  email: string | null;
  phone: string | null;
  qualification: string | null;
  subject_id: number | null;
  employment_date: string | null;
  status: string;
  subject?: Subject | null;
  classes?: SchoolClass[];
}

export interface Subject {
  id: number;
  name: string;
  code: string | null;
  class_id: number | null;
  teacher_id: number | null;
  class?: SchoolClass | null;
  teacher?: { id: number; name: string | null } | null;
}

export interface AcademicSession {
  id: number;
  name: string;
  start_date: string | null;
  end_date: string | null;
  is_current: boolean;
  terms?: Term[];
}

export interface Term {
  id: number;
  academic_session_id: number;
  name: string;
  start_date: string | null;
  end_date: string | null;
  is_current: boolean;
}

export interface StudentInput {
  admission_number?: string | null;
  first_name: string;
  last_name: string;
  date_of_birth: string;
  gender: string;
  class_id?: number | null;
  parent_id?: number | null;
  admission_date?: string | null;
  status?: string;
}

export interface TeacherInput {
  name: string;
  email: string;
  password?: string;
  phone?: string | null;
  qualification?: string | null;
  subject_id?: number | null;
  employment_date?: string | null;
  status?: string;
}

export interface ClassInput {
  name: string;
  section?: string | null;
  teacher_id?: number | null;
  academic_session_id?: number | null;
}

export interface SubjectInput {
  name: string;
  code?: string | null;
  class_id?: number | null;
  teacher_id?: number | null;
}

export interface SessionInput {
  name: string;
  start_date: string;
  end_date: string;
  is_current?: boolean;
}

export interface TermInput {
  academic_session_id: number;
  name: string;
  start_date: string;
  end_date: string;
  is_current?: boolean;
}

export interface ClassOption {
  id: number;
  name: string;
  section: string | null;
  academic_session_id: number | null;
  students_count: number;
}

/**
 * Admin parent directory row. `id` is the parent profile id;
 * `user_id`/`user_status` are the login account (disable/enable).
 */
export interface ParentProfile {
  id: number;
  user_id: number;
  name: string | null;
  email: string | null;
  phone: string | null;
  address: string | null;
  occupation: string | null;
  user_status: string | null;
  email_verified: boolean;
  children_count: number | null;
  created_at: string | null;
}

export interface ParentDetail extends ParentProfile {
  children: Student[];
}

export interface ParentInput {
  name?: string;
  phone?: string | null;
  address?: string | null;
  occupation?: string | null;
}

export type OfficerRole = 'admissions_officer' | 'finance_officer';

export interface Officer {
  id: number;
  name: string;
  email: string;
  role: OfficerRole;
  status: string;
  email_verified: boolean;
  created_at: string | null;
}

export interface OfficerInput {
  name: string;
  email: string;
  role: OfficerRole;
}

export interface ChildDetail extends Student {
  form_teacher: { id: number; name: string | null; email: string | null } | null;
  academic_session: AcademicSession | null;
  attendance_summary: { total_marked: number; attendance_percentage: number | null };
  published_results_count: number;
}

// ---------------------------------------------------------------------------
// Service
// ---------------------------------------------------------------------------

export const peopleService = {
  // Students
  listStudents(params?: {
    search?: string;
    class_id?: number;
    status?: string;
    page?: number;
    per_page?: number;
  }): Promise<PaginatedList<Student>> {
    return getList('/admin/students', params);
  },
  createStudent(input: StudentInput): Promise<Student> {
    return send('post', '/admin/students', input);
  },
  updateStudent(id: number, input: Partial<StudentInput>): Promise<Student> {
    return send('put', `/admin/students/${id}`, input);
  },
  deleteStudent(id: number): Promise<void> {
    return remove(`/admin/students/${id}`);
  },
  /** Provision/link the student's portal login (students.user_id). */
  provisionStudentAccount(
    id: number,
    email: string
  ): Promise<{ created: boolean; setup_email_sent: boolean }> {
    return send('post', `/admin/students/${id}/account`, { email });
  },
  async unlinkStudentAccount(id: number): Promise<Student> {
    const response = await api.delete(`/admin/students/${id}/account`);
    return unwrap(response.data as Envelope, 'Could not unlink.') as Student;
  },

  // Teachers
  listTeachers(params?: {
    search?: string;
    subject_id?: number;
    status?: string;
    page?: number;
    per_page?: number;
  }): Promise<PaginatedList<Teacher>> {
    return getList('/admin/teachers', params);
  },
  createTeacher(input: TeacherInput): Promise<Teacher> {
    return send('post', '/admin/teachers', input);
  },
  updateTeacher(id: number, input: Partial<TeacherInput>): Promise<Teacher> {
    return send('put', `/admin/teachers/${id}`, input);
  },
  deleteTeacher(id: number): Promise<void> {
    return remove(`/admin/teachers/${id}`);
  },

  // Classes & subjects (search/page/per_page supported; plain-array
  // responses from older backends normalise to a single page)
  async listClasses(params?: {
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<SchoolClass[]> {
    return (await getList<SchoolClass>('/admin/classes', params)).items;
  },
  listClassesPage(params?: {
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<PaginatedList<SchoolClass>> {
    return getList('/admin/classes', params);
  },
  createClass(input: ClassInput): Promise<SchoolClass> {
    return send('post', '/admin/classes', input);
  },
  updateClass(id: number, input: Partial<ClassInput>): Promise<SchoolClass> {
    return send('put', `/admin/classes/${id}`, input);
  },
  deleteClass(id: number): Promise<void> {
    return remove(`/admin/classes/${id}`);
  },
  async listSubjects(params?: {
    class_id?: number;
    teacher_id?: number;
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<Subject[]> {
    return (await getList<Subject>('/admin/subjects', params)).items;
  },
  listSubjectsPage(params?: {
    class_id?: number;
    teacher_id?: number;
    search?: string;
    page?: number;
    per_page?: number;
  }): Promise<PaginatedList<Subject>> {
    return getList('/admin/subjects', params);
  },
  createSubject(input: SubjectInput): Promise<Subject> {
    return send('post', '/admin/subjects', input);
  },
  updateSubject(id: number, input: Partial<SubjectInput>): Promise<Subject> {
    return send('put', `/admin/subjects/${id}`, input);
  },
  deleteSubject(id: number): Promise<void> {
    return remove(`/admin/subjects/${id}`);
  },

  // Academic sessions & terms
  async listSessions(): Promise<AcademicSession[]> {
    return (await getList<AcademicSession>('/admin/academic-sessions')).items;
  },
  createSession(input: SessionInput): Promise<AcademicSession> {
    return send('post', '/admin/academic-sessions', input);
  },
  updateSession(id: number, input: Partial<SessionInput>): Promise<AcademicSession> {
    return send('put', `/admin/academic-sessions/${id}`, input);
  },
  setCurrentSession(id: number): Promise<AcademicSession> {
    return send('post', `/admin/academic-sessions/${id}/set-current`);
  },
  deleteSession(id: number): Promise<void> {
    return remove(`/admin/academic-sessions/${id}`);
  },
  async listTerms(params?: { academic_session_id?: number }): Promise<Term[]> {
    return (await getList<Term>('/admin/terms', params)).items;
  },
  createTerm(input: TermInput): Promise<Term> {
    return send('post', '/admin/terms', input);
  },
  updateTerm(id: number, input: Partial<TermInput>): Promise<Term> {
    return send('put', `/admin/terms/${id}`, input);
  },
  setCurrentTerm(id: number): Promise<Term> {
    return send('post', `/admin/terms/${id}/set-current`);
  },
  deleteTerm(id: number): Promise<void> {
    return remove(`/admin/terms/${id}`);
  },

  // Account disable/enable (super_admin / school_admin). Disabling
  // revokes all sessions immediately and blocks login
  // (ACCOUNT_DISABLED); the backend refuses self-disable and
  // disabling the last active super admin.
  async setUserAccountStatus(
    userId: number,
    disabled: boolean
  ): Promise<{ id: number; status: string }> {
    return send(
      'post',
      `/admin/users/${userId}/${disabled ? 'disable' : 'enable'}`
    ) as Promise<{ id: number; status: string }>;
  },

  // Scoped class picker list (admins + admissions officers; minimal
  // fields, no teacher contact details).
  async listClassOptions(): Promise<ClassOption[]> {
    return (await getList<ClassOption>('/admin/class-options')).items;
  },

  // Admin parent directory (super_admin / school_admin)
  listParents(params?: {
    search?: string;
    status?: string;
    page?: number;
    per_page?: number;
  }): Promise<PaginatedList<ParentProfile>> {
    return getList('/admin/parents', params);
  },
  getParent(id: number): Promise<ParentDetail> {
    return getItem(`/admin/parents/${id}`);
  },
  updateParent(id: number, input: ParentInput): Promise<ParentDetail> {
    return send('patch', `/admin/parents/${id}`, input);
  },

  // Officer provisioning (super_admin / school_admin). Credentials go
  // through the emailed verification + password-set flow.
  async listOfficers(params?: {
    search?: string;
    role?: string;
    status?: string;
    page?: number;
    per_page?: number;
  }): Promise<Officer[]> {
    return (await getList<Officer>('/admin/officers', params)).items;
  },
  createOfficer(input: OfficerInput): Promise<Officer> {
    return send('post', '/admin/officers', input);
  },
  updateOfficer(
    id: number,
    input: { name?: string; role?: OfficerRole }
  ): Promise<Officer> {
    return send('patch', `/admin/officers/${id}`, input);
  },
  resendOfficerSetup(id: number): Promise<Officer> {
    return send('post', `/admin/officers/${id}/resend-setup`);
  },

  // Parent
  async listChildren(): Promise<Student[]> {
    return (await getList<Student>('/parent/children')).items;
  },
  getChild(id: number): Promise<ChildDetail> {
    return getItem(`/parent/children/${id}`);
  },
};
