import { api } from './client';
import type { Application, SchoolTour } from '@/types';

export const admissionsService = {
  async submitApplication(data: {
    applicant_name: string;
    applicant_email: string;
    applicant_phone: string;
    child_name: string;
    child_dob: string;
    child_gender: 'male' | 'female';
    desired_class_id?: number;
  }): Promise<{ success: boolean; data?: Application; message?: string }> {
    const response = await api.post('/admissions/applications', data);
    return response.data;
  },

  /** Tracking requires both the application number and the applicant email. */
  async trackApplication(
    applicationNumber: string,
    applicantEmail: string
  ): Promise<{ success: boolean; data?: Application; message?: string }> {
    const response = await api.get('/admissions/applications/track', {
      params: { application_number: applicationNumber, applicant_email: applicantEmail },
    });
    return response.data;
  },

  /**
   * Admin list (super_admin / school_admin / admissions_officer).
   * GET /admissions/applications?status&search&page — Laravel paginator
   * inside the {success, data} envelope.
   */
  async listApplications(params: {
    status?: string;
    search?: string;
    page?: number;
  } = {}): Promise<{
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

  /** PATCH /admissions/applications/{id}/status */
  async updateApplicationStatus(
    id: number,
    status: Application['status'],
    decisionNotes?: string
  ): Promise<Application> {
    const response = await api.patch(`/admissions/applications/${id}/status`, {
      status,
      ...(decisionNotes ? { decision_notes: decisionNotes } : {}),
    });
    return response.data?.data as Application;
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
