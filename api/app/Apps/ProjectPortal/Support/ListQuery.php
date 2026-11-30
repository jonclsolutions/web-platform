<?php
/**
 * @file ListQuery.php
 * @path api/app/Apps/ProjectPortal/Support/ListQuery.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared pieces of the admin lists of the project portal (projects, threads, sales
 *   leads, orders): the page size within limits and the text search / "contains" filters with
 *   the LIKE wildcards of the typed text escaped (PP-07, 2026-11 - `per_page=100000` loaded a
 *   whole table, `%` / `_` matched anything).
 * @dependencies App\Support\Database\Like
 */

namespace App\Apps\ProjectPortal\Support;

use App\Support\Database\Like;
use Illuminate\Http\Request;

final class ListQuery
{
    /** @description Largest page of a list (exports use `no_pagination`). */
    public const MAX_PER_PAGE = 100;

    /** @description Page size when the request names none. */
    public const DEFAULT_PER_PAGE = 15;

    /**
     * @description Page size of the request, between 1 and MAX_PER_PAGE.
     * @param Request $request
     * @return int
     */
    public static function perPage(Request $request): int
    {
        return max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', self::DEFAULT_PER_PAGE)));
    }

    /**
     * @description Adds "one of the columns contains the text" (OR inside one group).
     * @param \Illuminate\Database\Eloquent\Builder $query List query.
     * @param list<string> $columns Fixed column names of the code, never input.
     * @param string $text Text typed by the user.
     * @return void
     */
    public static function search($query, array $columns, string $text): void
    {
        $query->where(function ($group) use ($columns, $text) {
            foreach ($columns as $column) {
                Like::contains($group, $column, $text, 'or');
            }
        });
    }

    /**
     * @description Adds "column contains the value" for every filled filter of the request.
     * @param \Illuminate\Database\Eloquent\Builder $query List query.
     * @param Request $request
     * @param list<string> $columns Fixed column names of the code (also the parameter names).
     * @return void
     */
    public static function containsFilters($query, Request $request, array $columns): void
    {
        foreach ($columns as $column) {
            if ($request->filled($column)) {
                Like::contains($query, $column, (string) $request->input($column));
            }
        }
    }
}
