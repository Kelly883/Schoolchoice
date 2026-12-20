'use client';

import { useState, type FormEvent } from 'react';
import { Button } from './Button';
import { Input } from './Input';

/**
 * Search box for admin list pages. Submits on Enter / button (the API
 * search is server-side; firing per keystroke would hammer it), with a
 * clear action once a search is applied.
 */
export function SearchBar({
  value,
  onSearch,
  placeholder = 'Search…',
  label = 'Search',
  className,
}: {
  /** The currently applied search term. */
  value: string;
  onSearch: (term: string) => void;
  placeholder?: string;
  label?: string;
  className?: string;
}) {
  const [draft, setDraft] = useState(value);
  // Keep the box in sync when the applied term changes elsewhere
  // (e.g. Clear): adjust state during render, per React docs.
  const [syncedValue, setSyncedValue] = useState(value);
  if (value !== syncedValue) {
    setSyncedValue(value);
    setDraft(value);
  }

  function submit(event: FormEvent) {
    event.preventDefault();
    onSearch(draft.trim());
  }

  return (
    <form
      onSubmit={submit}
      role="search"
      className={`flex flex-wrap items-end gap-2 ${className ?? ''}`}
    >
      <div className="min-w-[220px] flex-1">
        <Input
          label={label}
          type="search"
          value={draft}
          onChange={(event) => setDraft(event.target.value)}
          placeholder={placeholder}
        />
      </div>
      <Button type="submit" variant="outline">
        Search
      </Button>
      {value && (
        <Button
          type="button"
          variant="ghost"
          onClick={() => {
            setDraft('');
            onSearch('');
          }}
        >
          Clear
        </Button>
      )}
    </form>
  );
}

/**
 * Previous/next pager for server-paginated lists. Renders nothing when
 * the API returned a single page (older backends that ignore
 * page/per_page), so it is safe to drop under any list.
 */
export function Pager({
  page,
  lastPage,
  total,
  onPageChange,
  itemLabel = 'records',
}: {
  page: number;
  lastPage: number | null;
  total?: number | null;
  onPageChange: (page: number) => void;
  itemLabel?: string;
}) {
  if (!lastPage || lastPage <= 1) {
    return total != null && total > 0 ? (
      <p className="text-sm text-neutral-500">
        {total} {itemLabel}
      </p>
    ) : null;
  }
  return (
    <nav
      aria-label="Pagination"
      className="flex flex-wrap items-center justify-between gap-3"
    >
      <p className="text-sm text-neutral-500" aria-live="polite">
        Page {page} of {lastPage}
        {total != null ? ` · ${total} ${itemLabel}` : ''}
      </p>
      <div className="flex gap-2">
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={page <= 1}
          onClick={() => onPageChange(page - 1)}
        >
          Previous
        </Button>
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={page >= lastPage}
          onClick={() => onPageChange(page + 1)}
        >
          Next
        </Button>
      </div>
    </nav>
  );
}
