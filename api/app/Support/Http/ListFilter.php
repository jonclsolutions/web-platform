<?php
/**
 * @file ListFilter.php
 * @path app/Support/Http/ListFilter.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Declarative filter conditions of the admin lists (filter builder "Pole · Operátor ·
 *   Hodnota", filter audit 2026-11-30): the query parameter `conditions` is a JSON list
 *   `[{"f":"status","o":"eq","v":"done"}, …]`. Each list declares the fields it may be filtered by
 *   (ListField); anything else is refused with 422 - only declared columns are ever compared, so
 *   a condition cannot probe hidden or masked columns.
 *
 *   How the conditions combine (the rule the builder shows as its "and / or" column):
 *   - the `eq` conditions of ONE field mean "any of these values" (status = done OR cancelled);
 *   - every other condition, and conditions of different fields, must all hold (AND).
 *
 *   The old parameters of each list (`status=new`, `search`, presets of links) keep working;
 *   the conditions are added to them.
 * @usage
 *   ListFilter::apply($query, $request, [
 *       'id'     => ListField::number('id'),
 *       'status' => ListField::choice('status', Model::STATUSES),
 *       'email'  => ListField::text('contact_email'),
 *   ]);
 * @note A day of a column of date and time is the day of the person (X-Timezone, AppTime::dayRange
 *   - the database keeps UTC, issue #86): "= 3. 12." is the range [00:00, 24:00) of that day in
 *   the zone of the browser. A column of a date only is compared as it is.
 * @note Lists of a model with an author (HasAuthorship, issue #82) also take `created_by_type`,
 *   `created_by_label`, `updated_by_type`, `updated_by_label` - added here for every such list.
 * @security Values are bound, columns come from the code (ListField), LIKE wildcards typed by
 *   the user are escaped (Like); at most MAX_CONDITIONS conditions of MAX_VALUE_LENGTH characters.
 * @dependencies ListField, App\Support\Database\Like, RequestText.
 */

namespace App\Support\Http;

use App\Support\Database\Like;
use App\Support\Time\AppTime;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use App\Support\Audit\Actor;

final class ListFilter
{
    /** @description Query parameter with the JSON list of conditions. */
    public const PARAM = 'conditions';

    /** @description Most conditions of one request. */
    public const MAX_CONDITIONS = 20;

    /** @description Longest value of one condition (characters). */
    public const MAX_VALUE_LENGTH = 200;

    /** @description Operators each field type takes (the builder offers the same lists). */
    public const OPERATORS = [
        'number' => ['eq', 'ne', 'gt', 'gte', 'lt', 'lte'],
        'date'   => ['eq', 'gt', 'gte', 'lt', 'lte'],
        'choice' => ['eq', 'ne'],
        'text'   => ['contains', 'eq', 'starts'],
    ];

    /**
     * @description The fields of the author of a record (issue #82) - every list of a model with
     *   HasAuthorship may be filtered by who created / changed it last, without declaring it.
     * @param mixed $query Index query of the list.
     * @return array<string, ListField>
     */
    private static function authorshipFields($query): array
    {
        $model = match (true) {
            $query instanceof \Illuminate\Database\Eloquent\Builder => $query->getModel(),
            $query instanceof \Illuminate\Database\Eloquent\Relations\Relation => $query->getRelated(),
            default => null,
        };
        if ($model === null || !method_exists($model, 'authorship')) {
            return [];
        }

        return [
            'created_by_type'  => ListField::choice($model->qualifyColumn('created_by_type'), Actor::TYPES),
            'created_by_label' => ListField::text($model->qualifyColumn('created_by_label')),
            'updated_by_type'  => ListField::choice($model->qualifyColumn('updated_by_type'), Actor::TYPES),
            'updated_by_label' => ListField::text($model->qualifyColumn('updated_by_label')),
        ];
    }

    /** @description SQL comparison of the ordering operators. */
    private const COMPARE = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

    /** @var array<string, bool> Whether a column keeps a date only (table.column => bool), per process. */
    private static array $dateOnly = [];

    /**
     * @description Applies the `conditions` of the request to the list query.
     * @param Builder|\Illuminate\Database\Eloquent\Builder $query Index query of the list.
     * @param Request $request List request.
     * @param array<string, ListField> $fields Fields the list may be filtered by (key = `f`).
     * @return void
     * @throws ValidationException 422 `conditions` - not a list, too many, an unknown field,
     *   an operator the field does not take or a value of a wrong form.
     */
    public static function apply($query, Request $request, array $fields): void
    {
        $raw = RequestText::of($request, self::PARAM);
        if ($raw === '') {
            return;
        }
        $fields += self::authorshipFields($query);

        $equal = [];
        foreach (self::parse($raw, $fields) as [$key, $op, $value]) {
            if ($op === 'eq') {
                $equal[$key][] = $value;
                continue;
            }
            self::condition($query, $fields[$key], $op, [$value]);
        }
        foreach ($equal as $key => $values) {
            self::condition($query, $fields[$key], 'eq', array_values(array_unique($values)));
        }
    }

    /**
     * @description Checks the JSON list and returns its conditions as [field, operator, value].
     * @param string $raw Value of the parameter.
     * @param array<string, ListField> $fields Declared fields.
     * @return array<int, array{0: string, 1: string, 2: string}>
     * @throws ValidationException
     */
    private static function parse(string $raw, array $fields): array
    {
        $list = json_decode($raw, true);
        if (!is_array($list) || !array_is_list($list)) {
            self::fail('The filter conditions must be a list.');
        }
        if (count($list) > self::MAX_CONDITIONS) {
            self::fail('At most ' . self::MAX_CONDITIONS . ' filter conditions are allowed.');
        }

        $out = [];
        foreach ($list as $i => $item) {
            $n = $i + 1;
            if (!is_array($item) || !is_string($item['f'] ?? null) || !is_string($item['o'] ?? null)) {
                self::fail("Condition {$n} needs a field and an operator.");
            }
            $key = $item['f'];
            $op = $item['o'];
            $field = $fields[$key] ?? null;
            if (!$field) {
                self::fail("The list cannot be filtered by \"{$key}\".");
            }
            if (!in_array($op, self::OPERATORS[$field->type], true)) {
                self::fail("The field \"{$key}\" does not take the operator \"{$op}\".");
            }
            $value = $item['v'] ?? null;
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                self::fail("Condition {$n} needs a value.");
            }
            $value = trim((string) $value);
            if ($value === '' || mb_strlen($value) > self::MAX_VALUE_LENGTH) {
                self::fail("The value of condition {$n} must have 1 to " . self::MAX_VALUE_LENGTH . ' characters.');
            }
            self::checkValue($field, $key, $value, $n);
            $out[] = [$key, $op, $value];
        }

        return $out;
    }

    /**
     * @description Refuses a value that does not fit the type of its field.
     * @throws ValidationException
     */
    private static function checkValue(ListField $field, string $key, string $value, int $n): void
    {
        $ok = match ($field->type) {
            'number' => is_numeric($value) && abs((float) $value) < 1e15,
            'date'   => self::isDay($value),
            'choice' => $field->values === null || in_array($value, $field->values, true),
            default  => true,
        };
        if (!$ok) {
            self::fail("The value of condition {$n} is not valid for \"{$key}\".");
        }
    }

    /**
     * @description Whether the value is a real day `YYYY-MM-DD`.
     */
    private static function isDay(string $value): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * @description A condition of a day: a column of a date only compares the day as it is; a column
     *   of date and time compares the UTC range of that day in the zone of the person (or of the
     *   installation for ListField::installationDay) - `eq` the
     *   range (any of the days), `gt` from the next day, `gte` from the day, `lt` before the day,
     *   `lte` before the next day.
     * @param Builder|\Illuminate\Database\Eloquent\Builder $query
     * @param string $column Column.
     * @param string $op Operator.
     * @param string[] $days Days "Y-m-d" (validated).
     * @param string|null $zone Zone of the days (null = the zone of the person; ListField::installationDay).
     * @return void
     */
    private static function dayCondition($query, string $column, string $op, array $days, ?string $zone = null): void
    {
        if (self::keepsDateOnly($query, $column)) {
            // whereDate: SQLite keeps a date cast as "Y-m-d 00:00:00"
            if ($op === 'eq') {
                $query->where(function ($q) use ($column, $days) {
                    foreach ($days as $day) {
                        $q->orWhereDate($column, '=', $day);
                    }
                });
                return;
            }
            $query->whereDate($column, self::COMPARE[$op], $days[0]);
            return;
        }
        if ($op === 'eq') {
            $query->where(function ($q) use ($column, $days, $zone) {
                foreach ($days as $day) {
                    [$from, $to] = AppTime::dayRange($day, $zone);
                    $q->orWhere(fn ($inner) => $inner->where($column, '>=', $from)->where($column, '<', $to));
                }
            });
            return;
        }
        [$from, $to] = AppTime::dayRange($days[0], $zone);
        match ($op) {
            'gt'  => $query->where($column, '>=', $to),
            'gte' => $query->where($column, '>=', $from),
            'lt'  => $query->where($column, '<', $from),
            default => $query->where($column, '<', $to),
        };
    }

    /**
     * @description Whether the column of the query keeps a date only (`date` type) - read once per
     *   process from the schema; unknown table or column = date and time.
     * @param Builder|\Illuminate\Database\Eloquent\Builder $query
     * @param string $column Column (possibly "table.column").
     * @return bool
     */
    private static function keepsDateOnly($query, string $column): bool
    {
        $table = str_contains($column, '.') ? strstr($column, '.', true) : (method_exists($query, 'getModel') ? $query->getModel()->getTable() : (string) ($query->from ?? ''));
        $name = str_contains($column, '.') ? substr((string) strrchr($column, '.'), 1) : $column;
        $key = "{$table}.{$name}";
        if (!array_key_exists($key, self::$dateOnly)) {
            try {
                self::$dateOnly[$key] = $table !== '' && strtolower(Schema::getColumnType($table, $name)) === 'date';
            } catch (\Throwable) {
                self::$dateOnly[$key] = false;
            }
        }

        return self::$dateOnly[$key];
    }

    /**
     * @description Adds one condition (for `eq`: all values of the field, any of them).
     * @param Builder|\Illuminate\Database\Eloquent\Builder $query
     * @param ListField $field Field of the condition.
     * @param string $op Operator.
     * @param string[] $values Value(s).
     */
    private static function condition($query, ListField $field, string $op, array $values): void
    {
        if ($field->apply) {
            ($field->apply)($query, $op, $values);
            return;
        }

        $column = (string) $field->column;
        $value = $values[0];

        if ($field->type === 'date') {
            self::dayCondition($query, $column, $op, $values, $field->zone);
            return;
        }

        match ($op) {
            'eq'       => $query->whereIn($column, $values),
            // "not X" keeps the rows without a value (an empty priority is not "low").
            'ne'       => $query->where(fn ($q) => $q->whereNull($column)->orWhere($column, '!=', $value)),
            'contains' => Like::contains($query, $column, $value),
            'starts'   => Like::startsWith($query, $column, $value),
            default    => $query->where($column, self::COMPARE[$op], $value),
        };
    }

    /**
     * @description Ends the request with 422 on the `conditions` parameter.
     * @throws ValidationException
     */
    private static function fail(string $message): never
    {
        throw ValidationException::withMessages([self::PARAM => [$message]]);
    }
}
