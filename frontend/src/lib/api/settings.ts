import { api } from './client';

export interface SchoolSettings {
  school_name: string;
  contact_email: string | null;
  contact_phone: string | null;
  address: string | null;
  /**
   * Refund issuance capability (backend REFUNDS_ENABLED gate, default
   * off). While false, refund create/approve/retry entry points are
   * hidden; read-only refund views stay available. Optional so an
   * older backend payload degrades to "disabled", never to enabled.
   */
  refunds_enabled?: boolean;
  updated_at: string | null;
}

export interface SchoolSettingsInput {
  school_name: string;
  contact_email: string | null;
  contact_phone: string | null;
  address: string | null;
}

export interface UserProfile {
  id: number;
  name: string;
  email: string;
  role: string;
  phone: string | null;
  address: string | null;
  occupation: string | null;
}

export interface AuditLogEntry {
  id: number;
  action: string;
  model_type: string | null;
  model_id: number | null;
  ip_address: string | null;
  user_agent: string | null;
  created_at: string;
  user: { id: number; name: string; email: string; role: string } | null;
}

export interface AuditLogPage {
  data: AuditLogEntry[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface AuditLogParams {
  action?: string;
  search?: string;
  date_from?: string;
  date_to?: string;
  page?: number;
  per_page?: number;
}

// The layouts remount on every page, so cache the public school profile
// for the session; an admin save refreshes the cache.
let schoolSettingsCache: Promise<SchoolSettings> | null = null;

export const settingsService = {
  school(): Promise<SchoolSettings> {
    if (!schoolSettingsCache) {
      schoolSettingsCache = api
        .get('/settings/school')
        .then(({ data }) => data.data as SchoolSettings)
        .catch((error) => {
          schoolSettingsCache = null;
          throw error;
        });
    }
    return schoolSettingsCache;
  },

  async updateSchool(input: SchoolSettingsInput): Promise<SchoolSettings> {
    const { data } = await api.put('/admin/settings/school', input);
    const updated = data.data as SchoolSettings;
    schoolSettingsCache = Promise.resolve(updated);
    return updated;
  },

  async profile(): Promise<UserProfile> {
    const { data } = await api.get('/auth/profile');
    return data.data as UserProfile;
  },

  async updateProfile(input: {
    name?: string;
    phone?: string | null;
    address?: string | null;
    occupation?: string | null;
  }): Promise<UserProfile> {
    const { data } = await api.patch('/auth/profile', input);
    return data.data as UserProfile;
  },

  async changePassword(input: {
    current_password: string;
    password: string;
    password_confirmation: string;
  }): Promise<void> {
    await api.post('/auth/password/change', input);
  },

  async auditLogs(params: AuditLogParams = {}): Promise<AuditLogPage> {
    const { data } = await api.get('/admin/audit-logs', { params });
    return data.data as AuditLogPage;
  },
};
