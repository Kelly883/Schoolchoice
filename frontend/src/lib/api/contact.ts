import { api } from './client';

export interface ContactMessage {
  name: string;
  email: string;
  phone?: string;
  subject?: string;
  message: string;
}

export const contactService = {
  async send(data: ContactMessage): Promise<{ success: boolean; message?: string }> {
    const response = await api.post('/contact', data);
    return response.data;
  },
};
