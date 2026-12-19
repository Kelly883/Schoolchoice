import { api } from './client';

export interface Testimonial {
  id: number;
  author_name: string;
  author_role: string | null;
  quote: string;
  is_published: boolean;
  sort_order: number;
}

export interface TestimonialInput {
  author_name: string;
  author_role: string | null;
  quote: string;
  is_published: boolean;
  sort_order: number;
}

export const testimonialsService = {
  async list(): Promise<Testimonial[]> {
    const { data } = await api.get('/admin/testimonials');
    return Array.isArray(data.data) ? (data.data as Testimonial[]) : [];
  },
  async create(input: TestimonialInput): Promise<Testimonial> {
    const { data } = await api.post('/admin/testimonials', input);
    return data.data as Testimonial;
  },
  async update(id: number, input: TestimonialInput): Promise<Testimonial> {
    const { data } = await api.put(`/admin/testimonials/${id}`, input);
    return data.data as Testimonial;
  },
  async remove(id: number): Promise<void> {
    await api.delete(`/admin/testimonials/${id}`);
  },
};
