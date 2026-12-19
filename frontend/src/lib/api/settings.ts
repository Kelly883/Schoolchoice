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
  /**
   * Assignments feature switch (default true). Optional so an older
   * backend payload degrades to "enabled"; only an explicit false
   * hides assignment entry points.
   */
  assignments_enabled?: boolean;
  /** Upload storage quotas in MB (0 = unlimited). */
  storage_quota_mb_per_user?: number;
  storage_quota_mb_school?: number;
  /** Application fee (admin-configured; zero/disabled = no fee). */
  application_fee_enabled?: boolean;
  application_fee_amount?: string;
  application_fee_required?: boolean;
  /** Admission-letter branding. */
  logo_url?: string | null;
  brand_primary_color?: string | null;
  brand_secondary_color?: string | null;
  admission_letter_body?: string | null;
  /** Public-site contact channels (derived URLs null = hidden). */
  whatsapp_number?: string | null;
  whatsapp_url?: string | null;
  map_latitude?: number | null;
  map_longitude?: number | null;
  map_embed_url?: string | null;
  map_link_url?: string | null;
  updated_at: string | null;
}

export interface SchoolSettingsInput {
  school_name: string;
  contact_email: string | null;
  contact_phone: string | null;
  address: string | null;
  application_fee_enabled?: boolean;
  application_fee_amount?: number;
  assignments_enabled?: boolean;
  storage_quota_mb_per_user?: number;
  storage_quota_mb_school?: number;
  logo_url?: string | null;
  brand_primary_color?: string | null;
  brand_secondary_color?: string | null;
  admission_letter_body?: string | null;
  whatsapp_number?: string | null;
  map_latitude?: number | null;
  map_longitude?: number | null;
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
