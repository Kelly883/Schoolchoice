import { api } from './client';
import type { User } from '@/types';

/**
 * Server-reported session deadlines (login / me / refresh responses).
 * All fields are optional: older backends omit `session` entirely and
 * the UI must then never invent a deadline or show an expiry warning.
 */
export interface SessionMeta {
  idleTimeoutMinutes: number | null;
  /** Client-clock epoch ms for the idle deadline, or null if unreported. */
  idleExpiresAt: number | null;
  /** Client-clock epoch ms for the absolute deadline, or null. */
  absoluteExpiresAt: number | null;
}

interface RawSessionMeta {
  idle_timeout_minutes?: unknown;
  idle_expires_at?: unknown;
  absolute_expires_at?: unknown;
  server_time?: unknown;
}

function parseTimestamp(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) {
    // Accept epoch seconds or milliseconds.
    return value < 10_000_000_000 ? value * 1000 : value;
  }
  if (typeof value === 'string' && value.trim()) {
    const parsed = Date.parse(value);
    return Number.isNaN(parsed) ? null : parsed;
  }
  return null;
}

/**
 * Normalise raw session meta into client-clock deadlines. When the
 * server reports `server_time`, deadlines are shifted by the measured
 * clock offset so a skewed client clock cannot warn early or late.
 * Returns null when no verifiable deadline was reported.
 */
export function parseSessionMeta(
  raw: unknown,
  receivedAt: number = Date.now()
): SessionMeta | null {
  if (!raw || typeof raw !== 'object') return null;
  const meta = raw as RawSessionMeta;
  const serverTime = parseTimestamp(meta.server_time);
  const offset = serverTime === null ? 0 : receivedAt - serverTime;
  const shift = (value: unknown): number | null => {
    const parsed = parseTimestamp(value);
    return parsed === null ? null : parsed + offset;
  };
  const idleExpiresAt = shift(meta.idle_expires_at);
  const absoluteExpiresAt = shift(meta.absolute_expires_at);
  if (idleExpiresAt === null && absoluteExpiresAt === null) return null;
  const idleTimeout =
    typeof meta.idle_timeout_minutes === 'number' &&
    Number.isFinite(meta.idle_timeout_minutes) &&
    meta.idle_timeout_minutes > 0
      ? meta.idle_timeout_minutes
      : null;
  return { idleTimeoutMinutes: idleTimeout, idleExpiresAt, absoluteExpiresAt };
}

/** Earliest reported deadline, or null when the server reported none. */
export function sessionDeadline(meta: SessionMeta | null): number | null {
  if (!meta) return null;
  const deadlines = [meta.idleExpiresAt, meta.absoluteExpiresAt].filter(
    (value): value is number => value !== null
  );
  return deadlines.length ? Math.min(...deadlines) : null;
}

interface LoginResponse {
  success: boolean;
  token?: string;
  user?: User;
  message?: string;
  session?: SessionMeta | null;
}

interface MessageResponse {
  success: boolean;
  message?: string;
}

export interface RefreshResponse {
  success: boolean;
  /** Present only if the backend rotates the token on refresh. */
  token?: string;
  user?: User;
  session: SessionMeta | null;
}

export const authService = {
  async login(email: string, password: string): Promise<LoginResponse> {
    const response = await api.post('/auth/login', { email, password });
    return { ...response.data, session: parseSessionMeta(response.data?.session) };
  },

  /** Registers the account; the API emails a verification link (no auto-login). */
  async register(data: { name: string; email: string; password: string; password_confirmation: string }): Promise<MessageResponse> {
    const response = await api.post('/auth/register', data);
    return response.data;
  },

  async verifyEmail(email: string, token: string): Promise<MessageResponse> {
    const response = await api.post('/auth/email/verify', { email, token });
    return response.data;
  },

  /** Generic response whether or not the account exists / is already verified. */
  async resendVerification(email: string): Promise<MessageResponse> {
    const response = await api.post('/auth/email/resend', { email });
    return response.data;
  },

  /** Generic response whether or not the account exists. */
  async forgotPassword(email: string): Promise<MessageResponse> {
    const response = await api.post('/auth/password/forgot', { email });
    return response.data;
  },

  async resetPassword(data: { email: string; token: string; password: string; password_confirmation: string }): Promise<MessageResponse> {
    const response = await api.post('/auth/password/reset', data);
    return response.data;
  },

  async logout(): Promise<void> {
    await api.post('/auth/logout');
  },

  async me(): Promise<{ success: boolean; user: User; session: SessionMeta | null }> {
    const response = await api.get('/auth/me');
    // Accept both { user } and { data: user } envelopes; session meta
    // may sit beside either.
    return {
      success: response.data.success,
      user: response.data.user ?? response.data.data,
      session: parseSessionMeta(response.data?.session ?? response.data?.data?.session),
    };
  },

  /**
   * Activity ping / "stay signed in": extends the idle deadline
   * server-side and returns fresh session meta. A 401 with code
   * SESSION_EXPIRED means the session is already gone.
   */
  async refresh(): Promise<RefreshResponse> {
    const response = await api.post('/auth/refresh');
    const data = response.data ?? {};
    return {
      success: data.success !== false,
      token: typeof data.token === 'string' ? data.token : undefined,
      user: data.user ?? undefined,
      session: parseSessionMeta(data.session ?? data.data?.session),
    };
  },
};
