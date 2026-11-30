<?php
/**
 * @file ListField.php
 * @path app/Support/Http/ListField.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One field a list of the admin may be filtered by with ListFilter conditions: its type
 *   (which operators it takes and how a value is checked), the column it compares and, for a
 *   field that is not a plain column (a relation, a price of another table), the closure that
 *   applies one condition.
 * @usage
 *   ListField::number('id'), ListField::text('contact_email'), ListField::date('created_at'),
 *   ListField::choice('status', ['new', 'done']),
 *   ListField::choice('role_id', null, fn ($q, string $op, array $values) => ...)
 * @dependencies ListFilter (operators of each type).
 */

namespace App\Support\Http;

use Closure;

final class ListField
{
    /**
     * @param string $type One of ListFilter::OPERATORS' keys (number, date, choice, text).
     * @param string|null $column Column compared (may be qualified, e.g. `users.full_name`); a fixed
     *   name of the code, never input. Null when $apply does the work.
     * @param string[]|null $values Allowed values of a choice (null = any text up to the length limit).
     * @param Closure|null $apply `fn (Builder $query, string $op, array $values): void` - applies one
     *   condition (`eq` gets every value of the field at once: any of them).
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $column,
        public readonly ?array $values = null,
        public readonly ?Closure $apply = null,
    ) {}

    /** @description A number column (ID, amount, count): = ≠ > ≥ < ≤. */
    public static function number(?string $column, ?Closure $apply = null): self
    {
        return new self('number', $column, null, $apply);
    }

    /** @description A date / date-time column compared by the day: = > ≥ < ≤. */
    public static function date(?string $column, ?Closure $apply = null): self
    {
        return new self('date', $column, null, $apply);
    }

    /** @description A text column: contains, equals, begins with. */
    public static function text(?string $column, ?Closure $apply = null): self
    {
        return new self('text', $column, null, $apply);
    }

    /**
     * @description A column with a fixed set of values (status, priority, a related id): = ≠.
     * @param string[]|null $values Allowed values (null = checked only for length).
     */
    public static function choice(?string $column, ?array $values = null, ?Closure $apply = null): self
    {
        return new self('choice', $column, $values === null ? null : array_map('strval', $values), $apply);
    }
}
