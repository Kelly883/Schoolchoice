/**
 * Shared defensive pagination helpers (wave 2).
 *
 * Admin list endpoints are gaining `search` / `page` / `per_page`, but
 * older backends may ignore those params and return a plain array.
 * Every list response is therefore normalised to the same shape:
 * a plain array becomes a single page, a Laravel paginator keeps its
 * totals, and anything unrecognised becomes an empty first page
 * rather than throwing in the page component.
 */

export interface PaginatedList<T> {
  items: T[];
  total: number | null;
  currentPage: number | null;
  lastPage: number | null;
}

export interface ListParams {
  search?: string;
  page?: number;
  per_page?: number;
  [key: string]: string | number | boolean | undefined;
}

/** Drop empty params so they never reach the query string. */
export function cleanListParams(
  params: ListParams = {}
): Record<string, string | number | boolean> {
  const cleaned: Record<string, string | number | boolean> = {};
  for (const [key, value] of Object.entries(params)) {
    if (value === undefined || value === null || value === '') continue;
    cleaned[key] = value;
  }
  return cleaned;
}

function asNumber(value: unknown): number | null {
  if (typeof value === 'number' && Number.isFinite(value)) return value;
  if (typeof value === 'string' && value.trim() !== '') {
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : null;
  }
  return null;
}

/**
 * Normalise the `data` member of an API envelope into a paginated
 * list. Handles: plain arrays, Laravel paginators
 * ({data,total,current_page,last_page}), resource collections with a
 * `meta` block, and `{items: [...]}` shapes.
 */
export function toPaginatedList<T>(data: unknown): PaginatedList<T> {
  if (Array.isArray(data)) {
    return { items: data as T[], total: data.length, currentPage: 1, lastPage: 1 };
  }
  if (data && typeof data === 'object') {
    const record = data as Record<string, unknown>;
    const meta =
      record.meta && typeof record.meta === 'object'
        ? (record.meta as Record<string, unknown>)
        : {};
    const rows = Array.isArray(record.data)
      ? record.data
      : Array.isArray(record.items)
        ? record.items
        : null;
    if (rows) {
      const total = asNumber(record.total ?? meta.total);
      const perPage = asNumber(record.per_page ?? meta.per_page);
      const lastPage =
        asNumber(record.last_page ?? meta.last_page) ??
        (total !== null && perPage !== null && perPage > 0
          ? Math.max(1, Math.ceil(total / perPage))
          : null);
      return {
        items: rows as T[],
        total,
        currentPage: asNumber(record.current_page ?? meta.current_page),
        lastPage,
      };
    }
  }
  return { items: [], total: null, currentPage: null, lastPage: null };
}
