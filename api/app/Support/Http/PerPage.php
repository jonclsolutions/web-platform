<?php
/**
 * @file PerPage.php
 * @path app/Support/Http/PerPage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page size of a list request (`per_page`): a whole number between 1 and MAX. Text or
 *   a missing value gives the default, a huge one is capped - `per_page=abc` ended in a 500 and
 *   `per_page=100000` loaded a whole table into one answer (security audit 2026-11-30, R-01; the
 *   project portal has the same limit in ListQuery, PP-07). A full export does not page at all
 *   (`no_pagination`), so the cap does not shorten it.
 * @usage $query->paginate(PerPage::of($request));
 * @dependencies none
 */

namespace App\Support\Http;

use Illuminate\Http\Request;

final class PerPage
{
    /** @description Default page size of the admin lists. */
    public const DEFAULT = 15;

    /** @description Largest page (the admin offers 5-50 rows). */
    public const MAX = 100;

    /**
     * @description Page size of the request.
     * @param Request $request List request with the optional `per_page`.
     * @param int $default Size when none / an invalid one is given.
     * @param int $max Largest allowed size.
     * @return int Size between 1 and $max.
     */
    public static function of(Request $request, int $default = self::DEFAULT, int $max = self::MAX): int
    {
        $value = $request->input('per_page');
        $size = is_numeric($value) ? (int) $value : $default;

        return max(1, min($max, $size));
    }
}
