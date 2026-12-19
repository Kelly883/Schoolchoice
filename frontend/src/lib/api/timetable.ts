import { api } from './client';

export interface TimetableEntry {
  id: number;
  class_id: number;
  class_name: string | null;
  subject_id: number;
  subject_name: string | null;
  teacher_id: number | null;
  teacher_name: string | null;
  /** ISO day of week: 1 = Monday ... 7 = Sunday. */
  day_of_week: number;
  start_time: string;
  end_time: string;
  room: string | null;
}

export interface TimetableEntryInput {
  class_id: number;
  subject_id: number;
  teacher_id: number | null;
  day_of_week: number;
  start_time: string;
  end_time: string;
  room: string | null;
}

export interface AdminTimetable {
  entries: TimetableEntry[];
  classes: { id: number; name: string }[];
  subjects: { id: number; name: string; code: string | null }[];
  teachers: { id: number; name: string }[];
}

export interface ParentTimetable {
  children: {
    id: number;
    first_name: string;
    last_name: string;
    class_id: number | null;
    class_name: string | null;
  }[];
  entries: TimetableEntry[];
}

export const DAY_NAMES = [
  'Monday',
  'Tuesday',
  'Wednesday',
  'Thursday',
  'Friday',
  'Saturday',
  'Sunday',
];

export const timetableService = {
  async adminList(classId?: number): Promise<AdminTimetable> {
    const { data } = await api.get('/admin/timetable', {
      params: classId ? { class_id: classId } : undefined,
    });
    return data.data as AdminTimetable;
  },

  async create(input: TimetableEntryInput): Promise<TimetableEntry> {
    const { data } = await api.post('/admin/timetable', input);
    return data.data as TimetableEntry;
  },

  async update(id: number, input: TimetableEntryInput): Promise<TimetableEntry> {
    const { data } = await api.put(`/admin/timetable/${id}`, input);
    return data.data as TimetableEntry;
  },

  async remove(id: number): Promise<void> {
    await api.delete(`/admin/timetable/${id}`);
  },

  async parentList(classId?: number): Promise<ParentTimetable> {
    const { data } = await api.get('/parent/timetable', {
      params: classId ? { class_id: classId } : undefined,
    });
    return data.data as ParentTimetable;
  },
};
