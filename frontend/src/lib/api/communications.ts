import { api, assertUploadSize } from './client';
import {
  cleanListParams,
  toPaginatedList,
  type ListParams,
  type PaginatedList,
} from './pagination';

export type { ListParams, PaginatedList };

/**
 * Communications API (announcements, messages, events/news/gallery
 * admin CRUD, parent calendar), against the backend contract:
 *
 * Admin (super_admin / school_admin):
 *   GET/POST        /admin/announcements
 *   GET/PUT/DELETE  /admin/announcements/{id}
 *   GET             /admin/announcement-classes
 *   GET/POST        /admin/messages            (POST needs recipient_id)
 *   GET             /admin/messages/{threadId} (marks read)
 *   POST            /admin/messages/{threadId}/reply | /read
 *   GET/POST        /admin/events | /admin/news | /admin/gallery
 *   GET/PUT/DELETE  /admin/events/{id} | /admin/news/{id} | /admin/gallery/{id}
 *                   (image uploads are multipart; updates with a file
 *                   are sent as POST + _method=PUT)
 * Parent:
 *   GET  /parent/announcements   (audience-scoped feed)
 *   GET/POST /parent/messages, GET /parent/messages/{threadId},
 *   POST /parent/messages/{threadId}/reply | /read
 *   GET  /parent/calendar        ({events, terms})
 *
 * Envelope: {success, data} / {success:false, message}.
 */

export type AnnouncementAudience = 'all' | 'parents' | 'teachers' | 'class';

export interface Announcement {
  id: number;
  title: string;
  content: string;
  audience: AnnouncementAudience;
  class_id: number | null;
  class_name: string | null;
  is_published: boolean;
  is_pinned: boolean;
  published_at: string | null;
  expires_at: string | null;
  publisher_name: string | null;
  created_at: string | null;
}

export interface AnnouncementInput {
  title: string;
  content: string;
  audience: AnnouncementAudience;
  class_id?: number | null;
  is_published: boolean;
  is_pinned: boolean;
  published_at?: string | null;
  expires_at?: string | null;
}

export interface ClassOption {
  id: number;
  name: string;
  section: string | null;
}

export interface MessageItem {
  id: number;
  thread_id: number;
  sender_id: number;
  sender_name: string | null;
  sender_role: string | null;
  recipient_id: number;
  subject: string | null;
  body: string;
  read_at: string | null;
  created_at: string | null;
}

export interface MessageThreadSummary {
  id: number;
  subject: string | null;
  parent_name: string | null;
  counterpart_name: string | null;
  counterpart_role: string | null;
  message_count: number;
  unread_count: number;
  last_message: MessageItem | null;
  updated_at: string | null;
}

export interface MessageThread {
  id: number;
  subject: string | null;
  parent_name: string | null;
  counterpart_name: string | null;
  counterpart_role: string | null;
  unread_count: number;
  messages: MessageItem[];
}

export interface ParentOption {
  id: number;
  name: string;
  email: string;
}

export interface SchoolEvent {
  id: number;
  title: string;
  description: string | null;
  event_date: string;
  end_date: string | null;
  location: string | null;
  image_url: string | null;
  is_public: boolean;
}

export interface EventInput {
  title: string;
  description?: string | null;
  event_date: string;
  end_date?: string | null;
  location?: string | null;
  is_public: boolean;
  image?: File | null;
  remove_image?: boolean;
}

export interface NewsArticle {
  id: number;
  title: string;
  slug: string;
  content: string;
  excerpt: string | null;
  category: string | null;
  featured_image: string | null;
  is_published: boolean;
  published_at: string | null;
}

export interface NewsInput {
  title: string;
  slug?: string | null;
  content: string;
  excerpt?: string | null;
  category?: string | null;
  is_published: boolean;
  published_at?: string | null;
  image?: File | null;
  remove_image?: boolean;
}

export interface GalleryItem {
  id: number;
  title: string;
  media_type: 'image' | 'video';
  image_url: string | null;
  video_url: string | null;
  video_embed_url: string | null;
  caption: string | null;
  category: string | null;
  is_featured: boolean;
  uploaded_at: string | null;
}

export interface GalleryInput {
  title: string;
  caption?: string | null;
  category?: string | null;
  is_featured: boolean;
  media_type: 'image' | 'video';
  video_url?: string | null;
  image?: File | null;
}

export interface CalendarTerm {
  id: number;
  name: string;
  academic_session_name: string | null;
  start_date: string;
  end_date: string;
  is_current: boolean;
}

export interface ParentCalendar {
  events: SchoolEvent[];
  terms: CalendarTerm[];
}

// ---------------------------------------------------------------------------
// Envelope helpers
// ---------------------------------------------------------------------------

interface Envelope {
  success?: boolean;
  message?: string;
  data?: unknown;
}

function unwrap<T>(body: Envelope, fallback: string): T {
  if (body && body.success === false) {
    throw new Error(body.message || fallback);
  }
  return body?.data as T;
}

async function getList<T>(
  url: string,
  fallback: string,
  params?: ListParams
): Promise<T[]> {
  const response = await api.get(url, { params: cleanListParams(params) });
  const data = unwrap<unknown>(response.data as Envelope, fallback);
  return toPaginatedList<T>(data).items;
}

/** Paginated variant: search/page/per_page (older backends ignore them
 *  and return a plain array, normalised to a single page). */
async function getPage<T>(
  url: string,
  fallback: string,
  params?: ListParams
): Promise<PaginatedList<T>> {
  const response = await api.get(url, { params: cleanListParams(params) });
  return toPaginatedList<T>(unwrap<unknown>(response.data as Envelope, fallback));
}

async function getItem<T>(
  url: string,
  fallback: string,
  params?: Record<string, unknown>
): Promise<T> {
  const response = await api.get(url, { params });
  const data = unwrap<T | null>(response.data as Envelope, fallback);
  if (data === null || data === undefined) throw new Error(fallback);
  return data;
}

/** Build multipart form data; booleans as 1/0 for Laravel validation. */
function toFormData(
  fields: Record<string, string | number | boolean | null | undefined>,
  image?: File | null,
  methodOverride?: 'PUT'
): FormData {
  const form = new FormData();
  if (methodOverride) form.append('_method', methodOverride);
  for (const [key, value] of Object.entries(fields)) {
    if (value === undefined) continue;
    if (value === null) {
      form.append(key, '');
    } else if (typeof value === 'boolean') {
      form.append(key, value ? '1' : '0');
    } else {
      form.append(key, String(value));
    }
  }
  assertUploadSize(image);
  if (image) form.append('image', image);
  return form;
}

// ---------------------------------------------------------------------------
// Service
// ---------------------------------------------------------------------------

export const communicationsService = {
  // ----- Announcements ---------------------------------------------------

  getAdminAnnouncements: (params?: ListParams) =>
    getList<Announcement>('/admin/announcements', 'Could not load announcements.', params),

  getAdminAnnouncementsPage: (params?: ListParams) =>
    getPage<Announcement>('/admin/announcements', 'Could not load announcements.', params),

  getAnnouncementClasses: () =>
    getList<ClassOption>('/admin/announcement-classes', 'Could not load classes.'),

  async createAnnouncement(input: AnnouncementInput): Promise<Announcement> {
    const response = await api.post('/admin/announcements', input);
    return unwrap(response.data as Envelope, 'Could not create the announcement.');
  },

  async updateAnnouncement(id: number, input: AnnouncementInput): Promise<Announcement> {
    const response = await api.put(`/admin/announcements/${id}`, input);
    return unwrap(response.data as Envelope, 'Could not update the announcement.');
  },

  async deleteAnnouncement(id: number): Promise<void> {
    const response = await api.delete(`/admin/announcements/${id}`);
    unwrap(response.data as Envelope, 'Could not delete the announcement.');
  },

  getParentAnnouncements: () =>
    getList<Announcement>('/parent/announcements', 'Could not load announcements.'),

  // ----- Messages ----------------------------------------------------------

  getThreads(scope: 'admin' | 'parent', params?: ListParams) {
    return getList<MessageThreadSummary>(
      `/${scope}/messages`,
      'Could not load conversations.',
      params
    );
  },

  getThreadsPage(scope: 'admin' | 'parent', params?: ListParams) {
    return getPage<MessageThreadSummary>(
      `/${scope}/messages`,
      'Could not load conversations.',
      params
    );
  },

  getThread(scope: 'admin' | 'parent', threadId: number) {
    return getItem<MessageThread>(
      `/${scope}/messages/${threadId}`,
      'Could not load this conversation.'
    );
  },

  getMessageParents: () =>
    getList<ParentOption>('/admin/messages/parents', 'Could not load parents.'),

  async startThread(
    scope: 'admin' | 'parent',
    input: { subject: string; body: string; recipient_id?: number }
  ): Promise<MessageThread> {
    const response = await api.post(`/${scope}/messages`, input);
    return unwrap(response.data as Envelope, 'Could not send the message.');
  },

  async replyToThread(
    scope: 'admin' | 'parent',
    threadId: number,
    body: string
  ): Promise<MessageItem> {
    const response = await api.post(`/${scope}/messages/${threadId}/reply`, { body });
    return unwrap(response.data as Envelope, 'Could not send the reply.');
  },

  // ----- Events ------------------------------------------------------------

  getAdminEvents: (params?: ListParams) =>
    getList<SchoolEvent>('/admin/events', 'Could not load events.', params),

  getAdminEventsPage: (params?: ListParams) =>
    getPage<SchoolEvent>('/admin/events', 'Could not load events.', params),

  async createEvent(input: EventInput): Promise<SchoolEvent> {
    const { image, remove_image, ...fields } = input;
    void remove_image;
    const response = await api.post('/admin/events', toFormData(fields, image));
    return unwrap(response.data as Envelope, 'Could not create the event.');
  },

  async updateEvent(id: number, input: EventInput): Promise<SchoolEvent> {
    const { image, ...fields } = input;
    const response = await api.post(
      `/admin/events/${id}`,
      toFormData(fields, image, 'PUT')
    );
    return unwrap(response.data as Envelope, 'Could not update the event.');
  },

  async deleteEvent(id: number): Promise<void> {
    const response = await api.delete(`/admin/events/${id}`);
    unwrap(response.data as Envelope, 'Could not delete the event.');
  },

  getParentCalendar: () =>
    getItem<ParentCalendar>('/parent/calendar', 'Could not load the calendar.'),

  /** Admin calendar: all events (internal included) + term dates. */
  getAdminCalendar: (range?: { from?: string; to?: string }) =>
    getItem<ParentCalendar>(
      '/admin/calendar',
      'Could not load the calendar.',
      range
    ),

  // ----- News --------------------------------------------------------------

  getAdminNews: (params?: ListParams) =>
    getList<NewsArticle>('/admin/news', 'Could not load news.', params),

  getAdminNewsPage: (params?: ListParams) =>
    getPage<NewsArticle>('/admin/news', 'Could not load news.', params),

  async createNews(input: NewsInput): Promise<NewsArticle> {
    const { image, remove_image, ...fields } = input;
    void remove_image;
    const response = await api.post('/admin/news', toFormData(fields, image));
    return unwrap(response.data as Envelope, 'Could not create the article.');
  },

  async updateNews(id: number, input: NewsInput): Promise<NewsArticle> {
    const { image, ...fields } = input;
    const response = await api.post(`/admin/news/${id}`, toFormData(fields, image, 'PUT'));
    return unwrap(response.data as Envelope, 'Could not update the article.');
  },

  async deleteNews(id: number): Promise<void> {
    const response = await api.delete(`/admin/news/${id}`);
    unwrap(response.data as Envelope, 'Could not delete the article.');
  },

  // ----- Gallery -------------------------------------------------------------

  getAdminGallery: (params?: ListParams) =>
    getList<GalleryItem>('/admin/gallery', 'Could not load the gallery.', params),

  getAdminGalleryPage: (params?: ListParams) =>
    getPage<GalleryItem>('/admin/gallery', 'Could not load the gallery.', params),

  async createGalleryItem(input: GalleryInput): Promise<GalleryItem> {
    const { image, ...fields } = input;
    const response = await api.post('/admin/gallery', toFormData(fields, image));
    return unwrap(response.data as Envelope, 'Could not add the gallery item.');
  },

  async updateGalleryItem(id: number, input: GalleryInput): Promise<GalleryItem> {
    const { image, ...fields } = input;
    const response = await api.post(
      `/admin/gallery/${id}`,
      toFormData(fields, image, 'PUT')
    );
    return unwrap(response.data as Envelope, 'Could not update the gallery item.');
  },

  async deleteGalleryItem(id: number): Promise<void> {
    const response = await api.delete(`/admin/gallery/${id}`);
    unwrap(response.data as Envelope, 'Could not delete the gallery item.');
  },
};

/** "12 Jan 2027, 09:30" — empty string for missing/invalid dates. */
export function formatDateTime(value: string | null | undefined): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  return date.toLocaleString(undefined, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function formatDateOnly(value: string | null | undefined): string {
  if (!value) return '';
  const date = new Date(value.length === 10 ? `${value}T00:00:00` : value);
  if (Number.isNaN(date.getTime())) return '';
  return date.toLocaleDateString(undefined, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  });
}

/** ISO timestamp -> value for <input type="datetime-local">. */
export function toDateTimeLocal(value: string | null | undefined): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}
