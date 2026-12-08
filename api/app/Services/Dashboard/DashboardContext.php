<?php
/**
 * @file DashboardContext.php
 * @path app/Services/Dashboard/DashboardContext.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description What a DashboardSource gets from the dashboard endpoints: the permission check of
 * the signed-in user for its module (view permission of the page AND the tab permission of the
 * module - the sysadmin role sees everything, the same rule as the admin calendar), the period of
 * the metrics (TrendRange) and builders of the metrics and the attention items in the shape the
 * admin expects - counts and sums only, never personal details (GDPR: a dashboard needs no
 * record). A metric counts records, different values or sums a column (an amount of money with
 * its currency - the e-shop); a derived metric (e.g. the average order) is built from series
 * computed by its source. A metric may be narrowed by a filter (e.g. the area of the log): it
 * brings the values to choose from and, for a chosen one, its narrowed series beside the whole one.
 * @dependencies TrendRange, App\Models\User
 */

namespace App\Services\Dashboard;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class DashboardContext
{
    /** @description Tones of a metric: how the admin colours its change against the previous period. */
    public const TONES = ['neutral', 'up_good', 'up_bad'];

    /** @description Most values offered by the filter of a metric. */
    public const MAX_FILTER_OPTIONS = 100;

    /** @description Severities of an attention item. */
    public const SEVERITIES = ['info', 'warning', 'danger'];

    /** @description Form of a currency code of a money metric (ISO 4217). */
    private const CURRENCY = '/^[A-Z]{3}$/';

    /**
     * @param string $module Module of the dashboard ('core' or an application id).
     * @param string $tabPermission Tab permission of the module.
     * @param array<int, string>|null $permissions Permission keys of the user (null = sysadmin).
     * @param User|null $user The signed-in account.
     * @param TrendRange $range Period of the metrics.
     * @param array<string, string> $filters Chosen values of the filters (`filter_<key>` of the
     *   request, validated as short plain texts) - a source reads only its own keys.
     */
    public function __construct(
        private readonly string $module,
        private readonly string $tabPermission,
        private readonly ?array $permissions,
        private readonly ?User $user,
        private readonly TrendRange $range,
        private readonly array $filters = [],
    ) {
    }

    /**
     * @description Period of the metrics (e.g. to narrow a query to it).
     * @return TrendRange
     */
    public function range(): TrendRange
    {
        return $this->range;
    }

    /**
     * @description Chosen value of a filter.
     * @param string $key Key of the filter (e.g. `log_module`).
     * @return string|null Null = all.
     */
    public function filter(string $key): ?string
    {
        return $this->filters[$key] ?? null;
    }

    /**
     * @description Module of the dashboard.
     * @return string
     */
    public function module(): string
    {
        return $this->module;
    }

    /**
     * @description The signed-in account (a source narrows a query by it, e.g. the rows of a log
     *   only the sysadmin reads).
     * @return User|null
     */
    public function user(): ?User
    {
        return $this->user;
    }

    /**
     * @description Permission keys of the user (null = sysadmin) - e.g. for AppManifest::openTo().
     * @return array<int, string>|null
     */
    public function permissions(): ?array
    {
        return $this->permissions;
    }

    /**
     * @description Whether the user has the sysadmin role.
     * @return bool
     */
    public function isSysadmin(): bool
    {
        return $this->permissions === null;
    }

    /**
     * @description May the user see data of the admin page with this view permission?
     * @param string $permission View permission key of the page.
     * @return bool
     */
    public function can(string $permission): bool
    {
        return $this->permissions === null
            || (in_array($this->tabPermission, $this->permissions, true) && in_array($permission, $this->permissions, true));
    }

    /**
     * @description One metric over time: the counts of its records by bucket in the current and
     *   the previous period, their sums and optionally the total now.
     * @param string $key Key of the metric (the admin translates `trend_<key>` of the dashboard).
     * @param Builder $query Records of the metric (with its conditions and the narrowing of the user).
     * @param string $column Moment column of a record (UTC) - a fixed name of the code.
     * @param string $tone neutral | up_good | up_bad (TONES; unknown = neutral).
     * @param int|null $total Count of all records now (e.g. all accounts), null = none shown.
     * @param int|null $keptDays How many days the records are kept (retention) when shorter than a
     *   year - the admin warns that an older part of the chart may be empty.
     * @param string|null $group Section of the nodes the metric belongs to (the admin translates
     *   `group_<group>`), null = no section.
     * @param string|null $distinct Count the different values of this column instead of the
     *   records (e.g. `user_id` = different people) - a fixed name of the code.
     * @param int|null $ratio A share in percent shown with the count (e.g. consents with
     *   analytics), null = none.
     * @param array{key: string, column: string}|null $filterBy The metric can be narrowed by the
     *   values of this column (a fixed name of the code) under this filter key - e.g. the area of
     *   the log `['key' => 'log_module', 'column' => 'module']`. Its options are the values of the
     *   records of the metric in the two periods (at most MAX_FILTER_OPTIONS), so no choice gives
     *   an empty chart by definition; the series of the node stay whole.
     * @param string|null $sum Sum this column instead of counting the records (e.g. the amount
     *   of an order, the persons of a reservation) - a fixed name of the code.
     * @param string|null $currency The values are money in this currency (ISO 4217, e.g. `EUR`) -
     *   the admin shows them as amounts; null = plain numbers.
     * @return array{key: string, group: string|null, tone: string, unit: string, currency: string|null,
     *   current: array<int, int|float>, previous: array<int, int|float>, current_sum: int|float,
     *   previous_sum: int|float, total: int|null, kept_days: int|null, ratio: int|null,
     *   filter: array{key: string, options: array<int, string>, value: string|null}|null,
     *   filtered: array{current: array<int, int|float>, previous: array<int, int|float>, current_sum: int|float, previous_sum: int|float}|null}
     */
    public function trend(
        string $key,
        Builder $query,
        string $column = 'created_at',
        string $tone = 'neutral',
        ?int $total = null,
        ?int $keptDays = null,
        ?string $group = null,
        ?string $distinct = null,
        ?int $ratio = null,
        ?array $filterBy = null,
        ?string $sum = null,
        ?string $currency = null,
    ): array {
        $count = fn (Builder $q): array => match (true) {
            $distinct !== null => $this->range->distinctSeries($q, $column, $distinct),
            $sum !== null      => $this->range->sumSeries($q, $column, $sum),
            default            => $this->range->series($q, $column),
        };
        $series = $count($query);
        $filter = null;
        $filtered = null;
        if ($filterBy !== null) {
            $options = $this->range->window((clone $query)->reorder(), $column)->distinct()->orderBy($filterBy['column'])
                ->limit(self::MAX_FILTER_OPTIONS)->pluck($filterBy['column'])->map(fn ($value) => (string) $value)->all();
            $value = $this->filter($filterBy['key']);
            $value = in_array($value, $options, true) ? $value : null;
            $filter = ['key' => $filterBy['key'], 'options' => $options, 'value' => $value];
            $filtered = $value === null ? null : $count((clone $query)->where($filterBy['column'], $value));
        }

        return $this->metric($key, $series, $tone, $group, $currency, $total, $keptDays, $ratio, $filter, $filtered);
    }

    /**
     * @description A metric of series its source computed itself (e.g. the average order = the
     *   sums of the amounts divided by the counts of the orders - average()).
     * @param string $key Key of the metric (`trend_<key>` of the dashboard).
     * @param array{current: array<int, int|float>, previous: array<int, int|float>, current_sum: int|float, previous_sum: int|float} $series
     * @param string $tone neutral | up_good | up_bad.
     * @param string|null $group Section of the nodes.
     * @param string|null $currency Money in this currency (ISO 4217), null = plain numbers.
     * @return array<string, mixed> The metric (the shape of trend()).
     */
    public function derived(string $key, array $series, string $tone = 'neutral', ?string $group = null, ?string $currency = null): array
    {
        return $this->metric($key, $series, $tone, $group, $currency);
    }

    /**
     * @description Average by bucket: the sums divided by the counts of the same bucket (0 for an
     *   empty bucket); the value of a period is its whole sum divided by its whole count.
     * @param array{current: array<int, int|float>, previous: array<int, int|float>, current_sum: int|float, previous_sum: int|float} $sums
     * @param array{current: array<int, int>, previous: array<int, int>, current_sum: int, previous_sum: int} $counts
     * @return array{current: array<int, float>, previous: array<int, float>, current_sum: float, previous_sum: float}
     *   Rounded to two decimals.
     */
    public static function average(array $sums, array $counts): array
    {
        $divide = fn (int|float $sum, int|float $count): float => $count > 0 ? round($sum / $count, 2) : 0.0;
        $each = fn (array $s, array $c): array => array_map($divide, $s, $c);

        return [
            'current'      => $each($sums['current'], $counts['current']),
            'previous'     => $each($sums['previous'], $counts['previous']),
            'current_sum'  => $divide($sums['current_sum'], $counts['current_sum']),
            'previous_sum' => $divide($sums['previous_sum'], $counts['previous_sum']),
        ];
    }

    /**
     * @description The shape of one metric for the admin.
     * @param string $key Key of the metric.
     * @param array{current: array<int, int|float>, previous: array<int, int|float>, current_sum: int|float, previous_sum: int|float} $series
     * @param string $tone Tone (TONES; unknown = neutral).
     * @param string|null $group Section of the nodes.
     * @param string|null $currency Currency of a money metric (a code of another form = plain numbers).
     * @param int|null $total Count of all records now.
     * @param int|null $keptDays Retention of the records.
     * @param int|null $ratio Share in percent.
     * @param array<string, mixed>|null $filter Filter of the chart.
     * @param array<string, mixed>|null $filtered Series of the chosen value of the filter.
     * @return array<string, mixed>
     */
    private function metric(
        string $key,
        array $series,
        string $tone,
        ?string $group,
        ?string $currency,
        ?int $total = null,
        ?int $keptDays = null,
        ?int $ratio = null,
        ?array $filter = null,
        ?array $filtered = null,
    ): array {
        $currency = $currency !== null && preg_match(self::CURRENCY, $currency) ? $currency : null;

        return [
            'key'          => $key,
            'group'        => $group,
            'tone'         => in_array($tone, self::TONES, true) ? $tone : 'neutral',
            'unit'         => $currency === null ? 'count' : 'money',
            'currency'     => $currency,
            'current'      => $series['current'],
            'previous'     => $series['previous'],
            'current_sum'  => $series['current_sum'],
            'previous_sum' => $series['previous_sum'],
            'total'        => $total,
            'kept_days'    => $keptDays,
            'ratio'        => $ratio,
            'filter'       => $filter,
            'filtered'     => $filtered,
        ];
    }

    /**
     * @description One matter that needs attention - null when there is nothing (count 0).
     * @param string $key Key of the item (the admin translates `attention_<key>` of the dashboard).
     * @param int $count Number of the records / problems.
     * @param string $link Admin page of the matter - preferably with its list preset (`?preset=…`).
     * @param string $severity info | warning | danger (SEVERITIES; unknown = warning).
     * @param bool $countable The count means something to show (false for a state such as "the
     *   system status is not checked" - the admin shows only the label).
     * @return array{key: string, count: int, link: string, severity: string, countable: bool}|null
     */
    public function attention(string $key, int $count, string $link, string $severity = 'warning', bool $countable = true): ?array
    {
        if ($count <= 0) {
            return null;
        }

        return [
            'key'       => $key,
            'count'     => $count,
            'link'      => $link,
            'severity'  => in_array($severity, self::SEVERITIES, true) ? $severity : 'warning',
            'countable' => $countable,
        ];
    }
}
