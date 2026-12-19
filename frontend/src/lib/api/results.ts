import { api } from './client';
import type { PaginatedList, Student, Term } from './people';

export interface ResultRecord {
  id: number;
  student_id: number;
  subject_id: number;
  term_id: number | null;
  score: number | null;
  max_score: number;
  percentage: number | null;
  grade: string | null;
  remarks: string | null;
  published: boolean;
  published_at: string | null;
  student?: { id: number; name: string; admission_number: string; class_id: number | null };
  subject?: { id: number; name: string; code: string | null };
  term?: Term;
}

export interface ParentResults {
  student: Student;
  summary: {
    published_results: number;
    average_percentage: number | null;
  };
  results: ResultRecord[];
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

export const resultsService = {
  async listAdmin(params?: {
    student_id?: number;
    subject_id?: number;
    term_id?: number;
    class_id?: number;
    published?: boolean;
    page?: number;
    per_page?: number;
  }): Promise<PaginatedList<ResultRecord>> {
    const response = await api.get('/admin/results', { params });
    const data = unwrap(response.data as Envelope, 'Could not load results.') as {
      data?: ResultRecord[];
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

  async saveResult(input: {
    student_id: number;
    subject_id: number;
    term_id: number;
    score: number;
    max_score?: number;
    remarks?: string | null;
  }): Promise<ResultRecord> {
    const response = await api.post('/admin/results', input);
    return unwrap(response.data as Envelope, 'Could not save result.') as ResultRecord;
  },

  async bulkSave(input: {
    subject_id: number;
    term_id: number;
    max_score?: number;
    entries: { student_id: number; score: number; remarks?: string | null }[];
  }): Promise<ResultRecord[]> {
    const response = await api.post('/admin/results/bulk', input);
    return unwrap(response.data as Envelope, 'Could not save results.') as ResultRecord[];
  },

  async updateResult(
    id: number,
    input: { score?: number; max_score?: number; remarks?: string | null }
  ): Promise<ResultRecord> {
    const response = await api.put(`/admin/results/${id}`, input);
    return unwrap(response.data as Envelope, 'Could not update result.') as ResultRecord;
  },

  async deleteResult(id: number): Promise<void> {
    const response = await api.delete(`/admin/results/${id}`);
    unwrap(response.data as Envelope, 'Could not delete result.');
  },

  async publish(id: number): Promise<ResultRecord> {
    const response = await api.post(`/admin/results/${id}/publish`);
    return unwrap(response.data as Envelope, 'Could not publish result.') as ResultRecord;
  },

  async unpublish(id: number): Promise<ResultRecord> {
    const response = await api.post(`/admin/results/${id}/unpublish`);
    return unwrap(response.data as Envelope, 'Could not unpublish result.') as ResultRecord;
  },

  async publishBulk(input: {
    term_id: number;
    class_id?: number;
    subject_id?: number;
  }): Promise<{ published_count: number }> {
    const response = await api.post('/admin/results/publish', input);
    return unwrap(response.data as Envelope, 'Could not publish results.') as {
      published_count: number;
    };
  },

  async parentResults(params?: {
    student_id?: number;
    term_id?: number;
  }): Promise<ParentResults[]> {
    const response = await api.get('/parent/results', { params });
    return unwrap(response.data as Envelope, 'Could not load results.') as ParentResults[];
  },
};
