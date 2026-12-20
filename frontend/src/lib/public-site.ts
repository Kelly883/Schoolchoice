import { cache } from 'react';
import type { Metadata } from 'next';
import { getSiteUrl } from '@/lib/site-url';

/**
 * Server-side access to the public (unauthenticated) API for the public
 * website: school settings, news, events, gallery and fee structures.
 *
 * Every fetch is best-effort. The site must build and render with the
 * backend absent, so failures resolve to a fallback / `{ ok: false }`
 * result that pages render as an honest empty or error state — never a
 * thrown error, and never fabricated content. Successful responses are
 * cached with ISR revalidation, so a page built while the backend was
 * down picks up real content within the revalidation window.
 */

const REVALIDATE_SECONDS = 300;
const FETCH_TIMEOUT_MS = 4000;

/**
 * Name shown until the school saves its real name in Admin → Settings.
 * NEXT_PUBLIC_SCHOOL_NAME can override it at deploy time. The backend's
 * seeded default ("SchoolName") is treated as "not configured yet" so
 * the placeholder never reaches a visitor.
 */
export const FALLBACK_SCHOOL_NAME =
  process.env.NEXT_PUBLIC_SCHOOL_NAME?.trim() || 'Our School';

const UNCONFIGURED_SCHOOL_NAME = 'SchoolName';

export interface PublicSchoolSettings {
  schoolName: string;
  contactEmail: string | null;
  contactPhone: string | null;
  address: string | null;
  /** wa.me link from settings; null hides the WhatsApp CTA. */
  whatsappUrl: string | null;
  /** Keyless Google Maps embed/link from settings; null hides the map. */
  mapEmbedUrl: string | null;
  mapLinkUrl: string | null;
  logoUrl: string | null;
  /** True when the name came from persisted settings (or the env override). */
  isConfigured: boolean;
}

export interface PublicNewsArticle {
  id: number;
  title: string;
  slug: string;
  content: string;
  excerpt: string | null;
  category: string | null;
  featured_image: string | null;
  published_at: string | null;
  updated_at?: string | null;
}

export interface PublicEvent {
  id: number;
  title: string;
  description: string | null;
  event_date: string;
  end_date: string | null;
  location: string | null;
  image_url: string | null;
}

export interface PublicGalleryItem {
  id: number;
  title: string;
  media_type?: 'image' | 'video';
  image_url: string | null;
  video_url?: string | null;
  /** Canonical YouTube/Vimeo embed URL (server-allowlisted). */
  video_embed_url?: string | null;
  caption: string | null;
  category: string | null;
  is_featured: boolean;
  uploaded_at: string | null;
}

export interface PublicTestimonial {
  id: number;
  author_name: string;
  author_role: string | null;
  quote: string;
}

export interface PublicFeeStructure {
  id: number;
  name: string;
  /** Laravel decimal columns serialise as strings; format via formatMoney. */
  amount: number | string;
  description: string | null;
  due_date: string | null;
  is_recurring: boolean;
  class_name: string | null;
  academic_session_name: string | null;
}

export type PublicResult<T> = { ok: true; data: T } | { ok: false };

function apiBaseUrl(): string {
  const base =
    process.env.API_URL ||
    process.env.NEXT_PUBLIC_API_URL ||
    'http://localhost:8000/api/v1';
  return base.replace(/\/+$/, '');
}

interface Envelope<T> {
  success?: boolean;
  data?: T;
}

async function fetchPublic<T>(
  path: string
): Promise<{ ok: true; data: T } | { ok: false; status?: number }> {
  try {
    const response = await fetch(`${apiBaseUrl()}${path}`, {
      headers: { Accept: 'application/json' },
      next: { revalidate: REVALIDATE_SECONDS },
      signal: AbortSignal.timeout(FETCH_TIMEOUT_MS),
    });
    if (!response.ok) return { ok: false, status: response.status };
    const body = (await response.json()) as Envelope<T>;
    if (body?.success === false || body?.data === undefined) {
      return { ok: false, status: response.status };
    }
    return { ok: true, data: body.data };
  } catch {
    // Backend unreachable / timed out / invalid JSON: caller renders its
    // fallback or error state.
    return { ok: false };
  }
}

async function fetchPublicList<T>(path: string): Promise<PublicResult<T[]>> {
  const result = await fetchPublic<unknown>(path);
  if (!result.ok) return { ok: false };
  return { ok: true, data: Array.isArray(result.data) ? (result.data as T[]) : [] };
}

interface RawSchoolSettings {
  school_name?: string | null;
  contact_email?: string | null;
  contact_phone?: string | null;
  address?: string | null;
  whatsapp_url?: string | null;
  map_embed_url?: string | null;
  map_link_url?: string | null;
  logo_url?: string | null;
}

function clean(value: string | null | undefined): string | null {
  const trimmed = value?.trim();
  return trimmed ? trimmed : null;
}

/** Persisted school profile, or a generic fallback when unavailable. */
export const getSchoolSettings = cache(
  async (): Promise<PublicSchoolSettings> => {
    const result = await fetchPublic<RawSchoolSettings>('/settings/school');
    const raw = result.ok ? result.data : null;
    const configuredName = clean(raw?.school_name);
    const isConfigured =
      configuredName !== null && configuredName !== UNCONFIGURED_SCHOOL_NAME;
    return {
      schoolName: isConfigured ? configuredName : FALLBACK_SCHOOL_NAME,
      contactEmail: clean(raw?.contact_email),
      contactPhone: clean(raw?.contact_phone),
      address: clean(raw?.address),
      whatsappUrl: clean(raw?.whatsapp_url),
      mapEmbedUrl: clean(raw?.map_embed_url),
      mapLinkUrl: clean(raw?.map_link_url),
      logoUrl: clean(raw?.logo_url),
      isConfigured: isConfigured || Boolean(process.env.NEXT_PUBLIC_SCHOOL_NAME?.trim()),
    };
  }
);

export function getPublicNews(
  limit?: number
): Promise<PublicResult<PublicNewsArticle[]>> {
  const query =
    limit && Number.isFinite(limit) && limit > 0
      ? `?limit=${Math.floor(limit)}`
      : '';
  return fetchPublicList<PublicNewsArticle>(`/news${query}`);
}

export type NewsArticleResult =
  | { status: 'ok'; article: PublicNewsArticle }
  | { status: 'not-found' }
  | { status: 'unavailable' };

export async function getPublicNewsArticle(
  slug: string
): Promise<NewsArticleResult> {
  const result = await fetchPublic<PublicNewsArticle>(
    `/news/${encodeURIComponent(slug)}`
  );
  if (result.ok) return { status: 'ok', article: result.data };
  return result.status === 404
    ? { status: 'not-found' }
    : { status: 'unavailable' };
}

export function getPublicEvents(): Promise<PublicResult<PublicEvent[]>> {
  return fetchPublicList<PublicEvent>('/events');
}

export interface PublicTermDate {
  id: string;
  name: string;
  start_date: string;
  end_date: string | null;
  kind: 'term' | 'session';
}

export interface PublicCalendar {
  events: PublicEvent[];
  termDates: PublicTermDate[];
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value && typeof value === 'object' && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;
}

function cleanTermDates(
  value: unknown,
  kind: PublicTermDate['kind']
): PublicTermDate[] {
  if (!Array.isArray(value)) return [];
  const dates: PublicTermDate[] = [];
  for (const entry of value) {
    const row = asRecord(entry);
    if (!row) continue;
    const name =
      typeof row.name === 'string'
        ? row.name.trim()
        : typeof row.title === 'string'
          ? row.title.trim()
          : '';
    const start =
      typeof row.start_date === 'string'
        ? row.start_date
        : typeof row.starts_at === 'string'
          ? row.starts_at
          : '';
    // Only real, dated entries from the API — never invented dates.
    if (!name || !start || Number.isNaN(Date.parse(start))) continue;
    const end =
      typeof row.end_date === 'string' && !Number.isNaN(Date.parse(row.end_date))
        ? row.end_date
        : typeof row.ends_at === 'string' && !Number.isNaN(Date.parse(row.ends_at))
          ? row.ends_at
          : null;
    dates.push({
      id: `${kind}-${String(row.id ?? name)}-${start}`,
      name,
      start_date: start,
      end_date: end,
      kind,
    });
  }
  return dates.sort((a, b) => a.start_date.localeCompare(b.start_date));
}

/**
 * Public school calendar. Prefers a dedicated public calendar endpoint
 * when the backend provides one (published events plus term/session
 * dates); otherwise falls back to the public events API alone. Every
 * shape is parsed defensively — absent fields render as absent, and
 * a total failure resolves to { ok: false } for an honest error state.
 */
export async function getPublicCalendar(): Promise<PublicResult<PublicCalendar>> {
  const calendar = await fetchPublic<unknown>('/calendar');
  if (calendar.ok) {
    const data = asRecord(calendar.data);
    if (Array.isArray(calendar.data)) {
      return {
        ok: true,
        data: { events: calendar.data as PublicEvent[], termDates: [] },
      };
    }
    if (data) {
      const events = Array.isArray(data.events)
        ? (data.events as PublicEvent[])
        : [];
      const termDates = [
        ...cleanTermDates(data.sessions ?? data.academic_sessions, 'session'),
        ...cleanTermDates(data.terms ?? data.term_dates, 'term'),
      ];
      if (events.length > 0 || termDates.length > 0 || Array.isArray(data.events)) {
        return { ok: true, data: { events, termDates } };
      }
    }
  }
  const events = await getPublicEvents();
  if (!events.ok) return { ok: false };
  return { ok: true, data: { events: events.data, termDates: [] } };
}

export function getPublicGallery(): Promise<PublicResult<PublicGalleryItem[]>> {
  return fetchPublicList<PublicGalleryItem>('/gallery');
}

export function getPublicTestimonials(): Promise<PublicResult<PublicTestimonial[]>> {
  return fetchPublicList<PublicTestimonial>('/testimonials');
}

export function getPublicFeeStructures(): Promise<
  PublicResult<PublicFeeStructure[]>
> {
  return fetchPublicList<PublicFeeStructure>('/fee-structures');
}

/**
 * Per-page metadata for public routes. The root layout supplies the
 * title template ("%s | <school name>") and metadataBase; this adds the
 * description, canonical path and matching Open Graph fields.
 */
export function pageMetadata({
  title,
  description,
  path,
}: {
  title: string;
  description: string;
  path: string;
}): Metadata {
  const url = `${getSiteUrl()}${path}`;
  return {
    title,
    description,
    alternates: { canonical: url },
    openGraph: {
      type: 'website',
      title,
      description,
      url,
      images: [{ url: '/og-image.png', width: 1200, height: 630 }],
    },
    twitter: {
      card: 'summary_large_image',
      title,
      description,
      images: ['/og-image.png'],
    },
  };
}

/** "12 January 2027" — empty string for missing/invalid dates. */
export function formatPublicDate(value: string | null | undefined): string {
  if (!value) return '';
  const date = new Date(value.length === 10 ? `${value}T00:00:00` : value);
  if (Number.isNaN(date.getTime())) return '';
  return date.toLocaleDateString('en-GB', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  });
}

/** "12 January 2027, 09:30" — empty string for missing/invalid dates. */
export function formatPublicDateTime(value: string | null | undefined): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  return date.toLocaleString('en-GB', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}
