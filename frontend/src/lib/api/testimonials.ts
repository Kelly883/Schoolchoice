import { api } from './client';
import {
  cleanListParams,
  toPaginatedList,
  type ListParams,
  type PaginatedList,
} from './pagination';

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
  async list(params?: ListParams): Promise<Testimonial[]> {
    return (await testimonialsService.listPage(params)).items;
  },
  async listPage(params?: ListParams): Promise<PaginatedList<Testimonial>> {
    const { data } = await api.get('/admin/testimonials', {
      params: cleanListParams(params),
    });
    return toPaginatedList<Testimonial>(data.data);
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
