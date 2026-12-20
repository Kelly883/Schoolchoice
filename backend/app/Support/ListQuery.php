<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Search + pagination for the previously hard-capped admin list
 * endpoints, backward-compatible by design:
 *
 *  - No `page`/`per_page` query params: the endpoint returns exactly
 *    what it returned before — a plain array in `data`, capped at the
 *    endpoint's historical cap (e.g. 200). Existing clients that
 *    expect `data` to be a list keep working unchanged.
 *  - `?per_page=N` (1..100, clamped) and/or `?page=N`: `data` becomes
 *    a Laravel paginator object ({data: [...], current_page, last_page,
 *    per_page, total, ...}), the same shape the applications/invoices/
 *    students lists already use. The cap no longer truncates: every
 *    matching row is reachable by paging.
 *  - `?search=term` (alias `?q=term` where the endpoint already used
 *    `q`): case-insensitive substring match over the endpoint's
 *    searchable columns, applied in both modes.
 */
class ListQuery
{
    public static function searchTerm(Request $request): ?string
    {
        foreach (['search', 'q'] as $key) {
            $value = $request->query($key);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * Case-insensitive substring search over plain columns of the
     * queried table. LOWER(...) LIKE with escaped wildcards so it
     * behaves the same on PostgreSQL (case-sensitive LIKE) and SQLite.
     *
     * @param  array<int, string>  $columns
     */
    public static function applySearch(Builder $query, Request $request, array $columns): Builder
    {
        $term = self::searchTerm($request);
        if ($term === null || $columns === []) {
            return $query;
        }

        $like = '%' . addcslashes(strtolower($term), '%_\\') . '%';
        $query->where(function (Builder $q) use ($columns, $like) {
            foreach ($columns as $column) {
                // Column names are developer-supplied constants, never
                // request input.
                $q->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '\\'", [$like]);
            }
        });

        return $query;
    }

    public static function wantsPagination(Request $request): bool
    {
        return $request->query('per_page') !== null || $request->query('page') !== null;
    }

    /**
     * Run the query in legacy-capped or paginated mode.
     *
     * @param  callable|null  $transform  Row presenter applied to each item.
     * @return mixed Collection (legacy) or LengthAwarePaginator (paginated)
     */
    public static function run(Builder $query, Request $request, int $legacyCap, ?callable $transform = null): mixed
    {
        if (self::wantsPagination($request)) {
            $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
            $paginator = $query->paginate($perPage);
            if ($transform !== null) {
                $paginator->getCollection()->transform($transform);
            }

            return $paginator;
        }

        $items = $query->limit($legacyCap)->get();
        if ($transform !== null) {
            $items = $items->map($transform)->values();
        }

        return $items;
    }
}
