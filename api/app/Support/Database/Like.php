<?php
/**
 * @file Like.php
 * @path app/Support/Database/Like.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A "contains" LIKE condition whose `%` and `_` typed by the user are plain characters,
 *   on every database of the platform (MariaDB / MySQL and SQLite of the tests): the escape
 *   character is `!`, named in the SQL (SQLite has no default escape character, a backslash would
 *   not work there).
 * @usage `Like::contains($query, 'user_plain', $request->input('user_plain'))`,
 *   `$q->orWhere(fn ($w) => Like::contains($w, 'origin', $search))`.
 * @dependencies none
 */

namespace App\Support\Database;

use Illuminate\Contracts\Database\Query\Builder;

final class Like
{
    /** @description Escape character of the patterns. */
    private const ESCAPE = '!';

    /**
     * @description Pattern "contains the value" with `!`, `%` and `_` escaped.
     * @param string $value Text typed by the user.
     * @return string
     */
    public static function pattern(string $value): string
    {
        return '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    /**
     * @description Adds "column contains the value" to the query (AND).
     * @param Builder|\Illuminate\Database\Eloquent\Builder $query Query.
     * @param string $column Column name - a fixed name of the code, never input.
     * @param string $value Text typed by the user.
     * @param string $boolean 'and' / 'or'.
     * @return void
     */
    public static function contains($query, string $column, string $value, string $boolean = 'and'): void
    {
        $query->whereRaw("{$column} LIKE ? ESCAPE '" . self::ESCAPE . "'", [self::pattern($value)], $boolean);
    }
}
