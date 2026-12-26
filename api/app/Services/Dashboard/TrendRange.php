<?php
/**
 * @file TrendRange.php
 * @path app/Services/Dashboard/TrendRange.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Period of the metrics of a dashboard and its buckets: `1m` = the last 30 days by
 * day, `3m` = the last 91 days by week (13 buckets), `6m` = the last 182 days by week (26
 * buckets) - each ends today and is compared with the same number of days right before it (the
 * previous period). The buckets are rolling (the last one ends today), so the current and the
 * previous period always have the same length. `all` = the whole history by calendar month, from
 * the first month with a record of any metric of the dashboard (trim()) to today - no previous
 * period to compare with (`compare` false, the previous series stay zero); at most
 * ALL_MAX_MONTHS months back.
 * @note Days are the days of the person (X-Timezone, issue #86): the database groups the moments
 *   (UTC) by hour - by quarter of an hour in a zone with a half-hour offset - and every group gets
 *   its local day here, so a login at 23:30 UTC is on the next day in Prague. At most 2 × 182 × 24
 *   rows per metric come back from the database, never the records themselves. `all` groups by
 *   month in the database (the moments shifted by the current offset of the zone - a record in
 *   the hour around midnight of the last day of a month in the other half of the year, summer /
 *   winter time, may fall into the neighbouring month): at most ALL_MAX_MONTHS rows per metric.
 * @dependencies App\Support\Time\AppTime
 */

namespace App\Services\Dashboard;

use App\Support\Time\AppTime;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class TrendRange
{
    /** @description Periods: key => [days, days of one bucket]. */
    public const RANGES = [
        '1m' => [30, 1],
        '3m' => [91, 7],
        '6m' => [182, 7],
    ];

    /** @description Default period of a dashboard. */
    public const DEFAULT = '3m';

    /** @description The whole history by month (no comparison). */
    public const ALL = 'all';

    /** @description How many months back `all` looks at most (ten years). */
    public const ALL_MAX_MONTHS = 120;

    /** @description The whole history by month (`all`). */
    private readonly bool $all;

    /** @description First bucket shown (`all`: the first month with a record - trim()). */
    private int $firstBucket = 0;

    /** @description Zone of the days. */
    private readonly string $zone;

    /** @description 00:00 of the first day of the current period (zone of the person). */
    private readonly Carbon $currentStart;

    /** @description 00:00 of the first day of the previous period. */
    private readonly Carbon $previousStart;

    /** @description 00:00 of tomorrow - the (exclusive) end of the current period. */
    private readonly Carbon $end;

    /**
     * @param string $key Key of the period (RANGES).
     * @param int $days Days of the period.
     * @param int $bucketDays Days of one bucket (1 = by day, 7 = by week).
     */
    private function __construct(
        public readonly string $key,
        public readonly int $days,
        public readonly int $bucketDays,
    ) {
        $this->zone = AppTime::zone();
        $this->all = $key === self::ALL;
        $this->end = Carbon::now($this->zone)->startOfDay()->addDay();
        // `all`: from the first day of the month ALL_MAX_MONTHS - 1 months back, no previous period
        $this->currentStart = $this->all
            ? Carbon::now($this->zone)->startOfMonth()->subMonthsNoOverflow(self::ALL_MAX_MONTHS - 1)
            : $this->end->copy()->subDays($days);
        $this->previousStart = $this->all ? $this->currentStart->copy() : $this->currentStart->copy()->subDays($days);
    }

    /**
     * @description Keys of all the periods (the validation of the request).
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return [...array_keys(self::RANGES), self::ALL];
    }

    /**
     * @description The period of a key.
     * @param string $key `1m` | `3m` | `6m` | `all` (validated by the controller).
     * @return self
     */
    public static function of(string $key): self
    {
        if ($key === self::ALL) {
            return new self(self::ALL, 0, 0);
        }
        [$days, $bucketDays] = self::RANGES[$key] ?? self::RANGES[self::DEFAULT];

        return new self(array_key_exists($key, self::RANGES) ? $key : self::DEFAULT, $days, $bucketDays);
    }

    /**
     * @description Number of buckets of one period.
     * @return int
     */
    public function bucketCount(): int
    {
        return $this->all ? self::ALL_MAX_MONTHS : intdiv($this->days, $this->bucketDays);
    }

    /**
     * @description `all`: cuts the months before the first month with a record of any of the
     *   metrics (also of a chosen filter), so the chart starts at the first occurrence; with no
     *   record at all only the current month stays. Other periods: unchanged.
     * @param array<int, array<string, mixed>> $metrics Metrics of the dashboard (DashboardContext).
     * @return array<int, array<string, mixed>> The same metrics, their series from the first month.
     */
    public function trim(array $metrics): array
    {
        if (! $this->all) {
            return $metrics;
        }
        $first = $this->bucketCount() - 1;
        foreach ($metrics as $metric) {
            foreach ([$metric['current'] ?? [], $metric['filtered']['current'] ?? []] as $series) {
                foreach ($series as $index => $value) {
                    if ($value != 0) {
                        $first = min($first, $index);
                        break;
                    }
                }
            }
        }
        $this->firstBucket = $first;
        $cut = fn (array $series): array => array_slice($series, $first);

        return array_map(function (array $metric) use ($cut): array {
            $metric['current'] = $cut($metric['current']);
            $metric['previous'] = $cut($metric['previous']);
            if (is_array($metric['filtered'] ?? null)) {
                $metric['filtered']['current'] = $cut($metric['filtered']['current']);
                $metric['filtered']['previous'] = $cut($metric['filtered']['previous']);
            }

            return $metric;
        }, $metrics);
    }

    /**
     * @description Description of the period for the answer.
     * @return array{range: string, days: int, bucket: string, compare: bool, from: string, to: string,
     *   previous_from: string|null, previous_to: string|null, labels: array<int, string>}
     *   `all` (after trim()): from the first month with a record, by month, no previous period.
     */
    public function describe(): array
    {
        if ($this->all) {
            $from = $this->currentStart->copy()->addMonthsNoOverflow($this->firstBucket);
            $labels = [];
            for ($i = $this->firstBucket; $i < $this->bucketCount(); $i++) {
                $labels[] = $this->currentStart->copy()->addMonthsNoOverflow($i)->toDateString();
            }

            return [
                'range'         => $this->key,
                'days'          => (int) $from->diffInDays($this->end),
                'bucket'        => 'month',
                'compare'       => false,
                'from'          => $from->toDateString(),
                'to'            => $this->end->copy()->subDay()->toDateString(),
                'previous_from' => null,
                'previous_to'   => null,
                'labels'        => $labels,
            ];
        }
        $labels = [];
        for ($i = 0; $i < $this->bucketCount(); $i++) {
            $labels[] = $this->currentStart->copy()->addDays($i * $this->bucketDays)->toDateString();
        }

        return [
            'range'         => $this->key,
            'days'          => $this->days,
            'bucket'        => $this->bucketDays === 1 ? 'day' : 'week',
            'compare'       => true,
            'from'          => $this->currentStart->toDateString(),
            'to'            => $this->end->copy()->subDay()->toDateString(),
            'previous_from' => $this->previousStart->toDateString(),
            'previous_to'   => $this->currentStart->copy()->subDay()->toDateString(),
            'labels'        => $labels,
        ];
    }

    /**
     * @description Counts of the records of a query by bucket, for the current and the previous
     *   period - grouped in the database, never loaded one by one.
     * @param Builder $query Records of the metric (with its conditions).
     * @param string $column Moment column of a record (UTC), a fixed name of the code - never input.
     * @return array{current: array<int, int>, previous: array<int, int>, current_sum: int, previous_sum: int}
     */
    public function series(Builder $query, string $column): array
    {
        $current = array_fill(0, $this->bucketCount(), 0);
        $previous = $current;
        foreach ($this->groups($query, $column) as [$index, $isCurrent, $count]) {
            if ($isCurrent) {
                $current[$index] += $count;
            } else {
                $previous[$index] += $count;
            }
        }

        return ['current' => $current, 'previous' => $previous, 'current_sum' => array_sum($current), 'previous_sum' => array_sum($previous)];
    }

    /**
     * @description Sums of a column of the records by bucket (e.g. the amounts of the orders), for
     *   the current and the previous period - summed in the database, never loaded one by one.
     * @param Builder $query Records of the metric (with its conditions).
     * @param string $column Moment column of a record (UTC) - a fixed name of the code.
     * @param string|Expression $sum Column of the summed values (e.g. `final_amount`), or an expression of columns - fixed in the code.
     * @return array{current: array<int, float>, previous: array<int, float>, current_sum: float, previous_sum: float}
     *   Rounded to two decimals (money).
     */
    public function sumSeries(Builder $query, string $column, string|Expression $sum): array
    {
        $current = array_fill(0, $this->bucketCount(), 0.0);
        $previous = $current;
        foreach ($this->groups($query, $column, sum: $sum) as [$index, $isCurrent, $value]) {
            if ($isCurrent) {
                $current[$index] += $value;
            } else {
                $previous[$index] += $value;
            }
        }
        $round = fn (array $values): array => array_map(fn (float $v): float => round($v, 2), $values);

        return [
            'current'      => $round($current),
            'previous'     => $round($previous),
            'current_sum'  => round(array_sum($current), 2),
            'previous_sum' => round(array_sum($previous), 2),
        ];
    }

    /**
     * @description Number of DIFFERENT values of a column by bucket (e.g. different accounts that
     *   signed in), for the current and the previous period; the sums are the different values
     *   of the whole period (one person on five days is 1, not 5). The database returns the
     *   pairs (group of a moment, value), never the records.
     * @param Builder $query Records of the metric (with its conditions).
     * @param string $column Moment column of a record (UTC) - a fixed name of the code.
     * @param string $distinct Column of the counted values (e.g. `user_id`) - a fixed name of the code.
     * @return array{current: array<int, int>, previous: array<int, int>, current_sum: int, previous_sum: int}
     */
    public function distinctSeries(Builder $query, string $column, string $distinct): array
    {
        $buckets = array_fill(0, 2 * $this->bucketCount(), []);
        $periods = [[], []];
        foreach ($this->groups($query, $column, $distinct) as [$index, $isCurrent, $value]) {
            $buckets[(int) $isCurrent * $this->bucketCount() + $index][$value] = true;
            $periods[(int) $isCurrent][$value] = true;
        }
        $counts = array_map('count', $buckets);

        return [
            'current'      => array_slice($counts, $this->bucketCount()),
            'previous'     => array_slice($counts, 0, $this->bucketCount()),
            'current_sum'  => count($periods[1]),
            'previous_sum' => count($periods[0]),
        ];
    }

    /**
     * @description Narrows a query to the current period (e.g. the share of a part of the
     *   records of a metric).
     * @param Builder $query The query (changed).
     * @param string $column Moment column (UTC) - a fixed name of the code.
     * @return Builder The same query.
     */
    public function current(Builder $query, string $column): Builder
    {
        return $query->where($column, '>=', $this->currentStart->copy()->utc())->where($column, '<', $this->end->copy()->utc());
    }

    /**
     * @description Narrows a query to the two periods (e.g. the options of a filter - only the
     *   values that occur in them).
     * @param Builder $query The query (changed).
     * @param string $column Moment column (UTC) - a fixed name of the code.
     * @return Builder The same query.
     */
    public function window(Builder $query, string $column): Builder
    {
        return $query->where($column, '>=', $this->previousStart->copy()->utc())->where($column, '<', $this->end->copy()->utc());
    }

    /**
     * @description The groups of a query in the two periods: [bucket, in the current period,
     *   count] - the value with a distinct column, the sum with a summed column. The database
     *   groups the moments by hour (by quarter of an hour in a zone with a half-hour offset); every
     *   group gets its local day by the calendar, so a day of 23 or 25 hours (summer time) is still
     *   one day. `all`: by month (monthGroups()).
     * @param Builder $query Records of the metric.
     * @param string $column Moment column (UTC).
     * @param string|null $distinct Column of the values to tell apart (null = counts).
     * @param string|Expression|null $sum Column (or expression) of the summed values (null = counts).
     * @return array<int, array{0: int, 1: bool, 2: int|float|string}> Bucket of its period (0 = the oldest).
     */
    private function groups(Builder $query, string $column, ?string $distinct = null, string|Expression|null $sum = null): array
    {
        if ($this->all) {
            return $this->monthGroups($query, $column, $distinct, $sum);
        }
        $quarter = $this->hasPartialHourOffset();
        $grammar = $query->getQuery()->getGrammar();
        $moment = $this->groupExpression($grammar->wrap($column), $quarter);
        $base = $this->window((clone $query)->reorder(), $column)->toBase();
        $rows = match (true) {
            $distinct !== null => $base->whereNotNull($distinct)->selectRaw("{$moment} as moment, {$grammar->wrap($distinct)} as aggregate")->groupBy('moment', 'aggregate')->get(),
            $sum !== null      => $base->selectRaw("{$moment} as moment, COALESCE(SUM({$grammar->wrap($sum)}), 0) as aggregate")->groupBy('moment')->get(),
            default            => $base->selectRaw("{$moment} as moment, COUNT(*) as aggregate")->groupBy('moment')->get(),
        };

        $dayIndex = [];
        for ($i = 0, $day = $this->previousStart->copy(); $i < 2 * $this->days; $i++, $day->addDay()) {
            $dayIndex[$day->toDateString()] = $i;
        }

        $groups = [];
        foreach ($rows as $row) {
            $local = Carbon::createFromFormat($quarter ? '!Y-m-d H:i' : '!Y-m-d H', (string) $row->moment, 'UTC')->setTimezone($this->zone);
            $day = $dayIndex[$local->toDateString()] ?? null;
            if ($day !== null) {
                $groups[] = [intdiv($day % $this->days, $this->bucketDays), $day >= $this->days, match (true) {
                    $distinct !== null => (string) $row->aggregate,
                    $sum !== null      => (float) $row->aggregate,
                    default            => (int) $row->aggregate,
                }];
            }
        }

        return $groups;
    }

    /**
     * @description The groups of `all` by calendar month of the zone: the database groups the
     *   moments shifted by the current offset of the zone by month ("Y-m"), so at most
     *   ALL_MAX_MONTHS rows come back.
     * @param Builder $query Records of the metric.
     * @param string $column Moment column (UTC).
     * @param string|null $distinct Column of the values to tell apart (null = counts).
     * @param string|Expression|null $sum Column (or expression) of the summed values (null = counts).
     * @return array<int, array{0: int, 1: bool, 2: int|float|string}> Month index 0 = the first month of the window.
     */
    private function monthGroups(Builder $query, string $column, ?string $distinct, string|Expression|null $sum): array
    {
        $grammar = $query->getQuery()->getGrammar();
        $offset = (int) Carbon::now($this->zone)->getOffset();
        $wrapped = $grammar->wrap($column);
        $month = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$wrapped}, '{$offset} seconds')"
            : "DATE_FORMAT(DATE_ADD({$wrapped}, INTERVAL {$offset} SECOND), '%Y-%m')";
        $base = $this->window((clone $query)->reorder(), $column)->toBase();
        $rows = match (true) {
            $distinct !== null => $base->whereNotNull($distinct)->selectRaw("{$month} as moment, {$grammar->wrap($distinct)} as aggregate")->groupBy('moment', 'aggregate')->get(),
            $sum !== null      => $base->selectRaw("{$month} as moment, COALESCE(SUM({$grammar->wrap($sum)}), 0) as aggregate")->groupBy('moment')->get(),
            default            => $base->selectRaw("{$month} as moment, COUNT(*) as aggregate")->groupBy('moment')->get(),
        };

        $start = (int) $this->currentStart->year * 12 + (int) $this->currentStart->month;
        $groups = [];
        foreach ($rows as $row) {
            [$year, $monthOfYear] = array_map('intval', explode('-', (string) $row->moment));
            $index = $year * 12 + $monthOfYear - $start;
            if ($index >= 0 && $index < $this->bucketCount()) {
                $groups[] = [$index, true, match (true) {
                    $distinct !== null => (string) $row->aggregate,
                    $sum !== null      => (float) $row->aggregate,
                    default            => (int) $row->aggregate,
                }];
            }
        }

        return $groups;
    }

    /**
     * @description Whether the zone is offset by a part of an hour (e.g. India +5:30) at the start
     *   or the end of the two periods - then the groups are quarters of an hour.
     * @return bool
     */
    private function hasPartialHourOffset(): bool
    {
        return $this->previousStart->getOffset() % 3600 !== 0 || $this->end->getOffset() % 3600 !== 0;
    }

    /**
     * @description SQL of the group of a moment: its hour ("Y-m-d H") or its quarter of an hour
     *   ("Y-m-d H:i") in UTC - SQLite (tests) or MySQL / MariaDB.
     * @param string $column Wrapped column name.
     * @param bool $quarter Quarters of an hour instead of hours.
     * @return string
     */
    private function groupExpression(string $column, bool $quarter): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return $quarter
                ? "strftime('%Y-%m-%d %H:', {$column}) || printf('%02d', (CAST(strftime('%M', {$column}) AS INTEGER) / 15) * 15)"
                : "strftime('%Y-%m-%d %H', {$column})";
        }

        return $quarter
            ? "CONCAT(DATE_FORMAT({$column}, '%Y-%m-%d %H:'), LPAD(FLOOR(MINUTE({$column}) / 15) * 15, 2, '0'))"
            : "DATE_FORMAT({$column}, '%Y-%m-%d %H')";
    }
}
