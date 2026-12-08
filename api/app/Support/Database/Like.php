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
 *   `$q->orWhere(fn ($w) => Like::contains($w, 'origin', $search))`; in a chain of conditions
 *   `$q->whereRaw(Like::sql('name'), [Like::pattern($s)])->orWhereRaw(Like::sql('code'), [Like::pattern($s)])`;
 *   `Like::startsWith(...)` for "begins with" (filter conditions, ListFilter).
 * @note (2026-11-30, filter audit A-03) Every "contains" search of the admin lists goes through
 *   this class - before, 48 conditions built `"%$s%"` by hand, so `_` and `%` typed by the user
 *   matched any character.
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
        return '%' . self::escape($value) . '%';
    }

    /**
     * @description Pattern "begins with the value" with `!`, `%` and `_` escaped.
     * @param string $value Text typed by the user.
     * @return string
     */
    public static function prefix(string $value): string
    {
        return self::escape($value) . '%';
    }

    /**
     * @description Pattern "ends with the value" with `!`, `%` and `_` escaped.
     * @param string $value Fixed text of the code or text typed by the user.
     * @return string
     */
    public static function suffix(string $value): string
    {
        return '%' . self::escape($value);
    }

    /**
     * @description SQL of one LIKE condition with the escape character, for `whereRaw()` /
     *   `orWhereRaw()` in a chain (the binding is `pattern()` / `prefix()`).
     * @param string $column Column name - a fixed name of the code, never input.
     * @return string `column LIKE ? ESCAPE '!'`
     */
    public static function sql(string $column): string
    {
        return "{$column} LIKE ? ESCAPE '" . self::ESCAPE . "'";
    }

    /**
     * @description The value with the LIKE wildcards made plain characters.
     */
    private static function escape(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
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
        $query->whereRaw(self::sql($column), [self::pattern($value)], $boolean);
    }

    /**
     * @description Adds "column begins with the value" to the query.
     * @param Builder|\Illuminate\Database\Eloquent\Builder $query Query.
     * @param string $column Column name - a fixed name of the code, never input.
     * @param string $value Text typed by the user.
     * @param string $boolean 'and' / 'or'.
     * @return void
     */
    public static function startsWith($query, string $column, string $value, string $boolean = 'and'): void
    {
        $query->whereRaw(self::sql($column), [self::prefix($value)], $boolean);
    }
}
