import { api } from './client';
import type { User } from '@/types';

interface LoginResponse {
  success: boolean;
  token?: string;
  user?: User;
  message?: string;
}

interface MessageResponse {
  success: boolean;
  message?: string;
}

export const authService = {
  async login(email: string, password: string): Promise<LoginResponse> {
    const response = await api.post('/auth/login', { email, password });
    return response.data;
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

  async me(): Promise<{ success: boolean; user: User }> {
    const response = await api.get('/auth/me');
    // Accept both { user } and { data: user } envelopes.
    return { success: response.data.success, user: response.data.user ?? response.data.data };
  },
};
