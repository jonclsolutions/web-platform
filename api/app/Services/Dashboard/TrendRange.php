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
 * previous period always have the same length.
 * @note Days are the days of the person (X-Timezone, issue #86): the database groups the moments
 *   (UTC) by hour - by quarter of an hour in a zone with a half-hour offset - and every group gets
 *   its local day here, so a login at 23:30 UTC is on the next day in Prague. At most 2 × 182 × 24
 *   rows per metric come back from the database, never the records themselves.
 * @dependencies App\Support\Time\AppTime
 */

namespace App\Services\Dashboard;

use App\Support\Time\AppTime;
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
        $this->end = Carbon::now($this->zone)->startOfDay()->addDay();
        $this->currentStart = $this->end->copy()->subDays($days);
        $this->previousStart = $this->currentStart->copy()->subDays($days);
    }

    /**
     * @description The period of a key.
     * @param string $key `1m` | `3m` | `6m` (validated by the controller).
     * @return self
     */
    public static function of(string $key): self
    {
        [$days, $bucketDays] = self::RANGES[$key] ?? self::RANGES[self::DEFAULT];

        return new self(array_key_exists($key, self::RANGES) ? $key : self::DEFAULT, $days, $bucketDays);
    }

    /**
     * @description Number of buckets of one period.
     * @return int
     */
    public function bucketCount(): int
    {
        return intdiv($this->days, $this->bucketDays);
    }

    /**
     * @description Description of the period for the answer.
     * @return array{range: string, days: int, bucket: string, from: string, to: string,
     *   previous_from: string, previous_to: string, labels: array<int, string>}
     */
    public function describe(): array
    {
        $labels = [];
        for ($i = 0; $i < $this->bucketCount(); $i++) {
            $labels[] = $this->currentStart->copy()->addDays($i * $this->bucketDays)->toDateString();
        }

        return [
            'range'         => $this->key,
            'days'          => $this->days,
            'bucket'        => $this->bucketDays === 1 ? 'day' : 'week',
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
        foreach ($this->groups($query, $column) as [$day, $count]) {
            $index = intdiv($day % $this->days, $this->bucketDays);
            if ($day < $this->days) {
                $previous[$index] += $count;
            } else {
                $current[$index] += $count;
            }
        }

        return ['current' => $current, 'previous' => $previous, 'current_sum' => array_sum($current), 'previous_sum' => array_sum($previous)];
    }

    /**
     * @description Sums of a column of the records by bucket (e.g. the amounts of the orders), for
     *   the current and the previous period - summed in the database, never loaded one by one.
     * @param Builder $query Records of the metric (with its conditions).
     * @param string $column Moment column of a record (UTC) - a fixed name of the code.
     * @param string $sum Column of the summed values (e.g. `final_amount`) - a fixed name of the code.
     * @return array{current: array<int, float>, previous: array<int, float>, current_sum: float, previous_sum: float}
     *   Rounded to two decimals (money).
     */
    public function sumSeries(Builder $query, string $column, string $sum): array
    {
        $current = array_fill(0, $this->bucketCount(), 0.0);
        $previous = $current;
        foreach ($this->groups($query, $column, sum: $sum) as [$day, $value]) {
            $index = intdiv($day % $this->days, $this->bucketDays);
            if ($day < $this->days) {
                $previous[$index] += $value;
            } else {
                $current[$index] += $value;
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
        foreach ($this->groups($query, $column, $distinct) as [$day, $value]) {
            $isCurrent = $day >= $this->days ? 1 : 0;
            $buckets[$isCurrent * $this->bucketCount() + intdiv($day % $this->days, $this->bucketDays)][$value] = true;
            $periods[$isCurrent][$value] = true;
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
     * @description The groups of a query in the two periods: [day index, count] - [day index,
     *   value] with a distinct column, [day index, sum] with a summed column. The database groups
     *   the moments by hour (by quarter of an hour in a zone with a half-hour offset); every group
     *   gets its local day by the calendar, so a day of 23 or 25 hours (summer time) is still one day.
     * @param Builder $query Records of the metric.
     * @param string $column Moment column (UTC).
     * @param string|null $distinct Column of the values to tell apart (null = counts).
     * @param string|null $sum Column of the summed values (null = counts).
     * @return array<int, array{0: int, 1: int|float|string}> Day index 0 = first day of the previous period.
     */
    private function groups(Builder $query, string $column, ?string $distinct = null, ?string $sum = null): array
    {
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
                $groups[] = [$day, match (true) {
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
