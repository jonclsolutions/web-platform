<?php
/**
 * @file 2026_12_04_000000_times_to_utc.php
 * @path api/database/migrations/2026_12_04_000000_times_to_utc.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Moves every stored time from the zone of the installation (APP_TIMEZONE, until now
 *   also the zone of the application) to UTC - from this release the application and the database
 *   work in UTC (issue #86, config app.timezone / database `timezone` +00:00). Every column of date
 *   and time of every table (not the columns of a date only) and the values of times in the
 *   history of records (`core_record_history.changes`, now ISO 8601 with the offset).
 * @note The shift follows the summer time: one UPDATE per table with a CASE per period of the same
 *   offset - the original value decides, so no row is moved twice; no time zone tables of the
 *   database are needed. A time of the doubled autumn hour is taken as summer time; a time of the
 *   missing spring hour (it can never have been written) is left as it is.
 * @note Which values were local:
 *   - a database server in UTC (Docker, SQLite): every value the application wrote; the columns only
 *     ever filled by the default of the database (CURRENT_TIMESTAMP - UTC already) are left alone
 *     (UTC_DEFAULT_COLUMNS);
 *   - a server in a local zone (shared hosting): its TIMESTAMP columns are already UTC inside the
 *     database (the session +00:00 shows them right), only the DATETIME columns are moved - all of
 *     them (the default of such a server wrote the local time too). The zone of such a server is
 *     taken to be APP_TIMEZONE.
 * @note A large database (audit 2026-12-03 U6): one transaction per table, the rows in batches of
 *   BATCH ids, one MIN / MAX query per table; a finished table is noted in the helper table
 *   PROGRESS_TABLE - a migration stopped in the middle continues with the next table when run
 *   again (no table is moved twice). The helper table is dropped at the end. down() moves
 *   everything back the same way.
 * @note A server in a local zone other than APP_TIMEZONE (U10): the migration stops before any
 *   change - the times it wrote by default would be moved by a wrong offset.
 * @note Rows inserted without a time by a seeder (`DB::table()->insert`, FAQ, KB…) got the UTC
 *   default of the database and move 1-2 h earlier - data of a seed only, accepted (U11).
 * @dependencies config app.display_timezone (the zone the times were written in), Schema, DB.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Columns only ever filled by the default of the database (pivot tables, models
     *   without timestamps that never set them) - on a server in UTC they hold UTC already.
     */
    private const UTC_DEFAULT_COLUMNS = [
        'core_permissions.created_at',
        'user_permissions.created_at',
        'shop_product_categories.created_at',
        'shop_product_categories.updated_at',
        'shop_order_items.created_at',
        'shop_order_items.updated_at',
        'shop_product_images.created_at',
        'password_reset_tokens.created_at',
        'two_factor_codes.created_at',
    ];

    /** @description Helper table of the finished tables (dropped at the end). */
    private const PROGRESS_TABLE = 'utc_migration_progress';

    /** @description Tables of the framework without times of people (jobs and cache keep numbers). */
    private const SKIPPED_TABLES = ['migrations', self::PROGRESS_TABLE];

    /** @description Rows of one UPDATE (ids). */
    private const BATCH = 10000;

    /** @description A stored time without a zone in the JSON of the history ("2026-12-03 21:15:00"). */
    private const NAIVE_TIME = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

    /**
     * @description Local times → UTC.
     * @return void
     */
    public function up(): void
    {
        $this->run(-1);
    }

    /**
     * @description UTC → local times (the state before this release).
     * @return void
     */
    public function down(): void
    {
        $this->run(1);
    }

    /**
     * @description Moves the columns and the history, table by table (see the file description).
     * @param int $direction -1 local → UTC, +1 UTC → local.
     * @return void
     * @throws RuntimeException A server in another local zone than the installation (U10).
     */
    private function run(int $direction): void
    {
        $zone = (string) config('app.display_timezone', 'UTC');
        $driver = DB::connection()->getDriverName();
        if ($zone === 'UTC' || !in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            return;
        }
        $serverOffset = $this->serverOffsetMinutes($driver);
        $serverUtc = $serverOffset === 0;
        $zoneOffset = intdiv((new DateTimeZone($zone))->getOffset(new DateTimeImmutable('now')), 60);
        if (!$serverUtc && $serverOffset !== $zoneOffset) {
            throw new RuntimeException("The database server runs {$serverOffset} minutes from UTC, the installation ({$zone}) {$zoneOffset} - "
                . 'set APP_TIMEZONE to the zone of the database server before this migration (or the server to UTC); nothing was changed.');
        }

        if (!Schema::hasTable(self::PROGRESS_TABLE)) {
            Schema::create(self::PROGRESS_TABLE, function (Blueprint $table) {
                $table->string('table_name', 191);
                $table->smallInteger('direction');
                $table->primary(['table_name', 'direction']);
            });
        }
        $done = DB::table(self::PROGRESS_TABLE)->where('direction', $direction)->pluck('table_name')->all();
        foreach ($this->tables() as $table) {
            if (in_array($table, $done, true)) {
                continue;
            }
            DB::transaction(function () use ($table, $zone, $direction, $serverUtc, $driver) {
                $columns = $this->columns($table, $serverUtc);
                if ($columns !== []) {
                    $this->shiftTable($table, $columns, $zone, $direction, $driver === 'sqlite');
                }
                if ($table === 'core_record_history') {
                    $this->shiftHistory($zone, $direction);
                }
                DB::table(self::PROGRESS_TABLE)->insert(['table_name' => $table, 'direction' => $direction]);
            });
        }
        Schema::drop(self::PROGRESS_TABLE);
    }

    /**
     * @description Offset of the server of the database now, in minutes (its own zone, not the
     *   session of the application - that is +00:00 from this release): SQLite always 0; MySQL /
     *   MariaDB the difference of NOW() and UTC_TIMESTAMP() in a session of the server's zone.
     * @param string $driver Driver of the connection.
     * @return int
     */
    private function serverOffsetMinutes(string $driver): int
    {
        if ($driver === 'sqlite') {
            return 0;
        }
        DB::statement('SET time_zone = DEFAULT');
        try {
            return (int) DB::selectOne('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW()) AS diff')->diff;
        } finally {
            DB::statement("SET time_zone = '+00:00'");
        }
    }

    /**
     * @description Tables of the database (without the skipped ones).
     * @return array<int, string>
     */
    private function tables(): array
    {
        $tables = array_map(fn (array $table) => (string) $table['name'], Schema::getTables());

        return array_values(array_diff($tables, self::SKIPPED_TABLES));
    }

    /**
     * @description Columns of date and time to move in a table.
     * @param string $table Table.
     * @param bool $serverUtc The server kept UTC (see the file description).
     * @return array<int, string>
     */
    private function columns(string $table, bool $serverUtc): array
    {
        $columns = [];
        foreach (Schema::getColumns($table) as $column) {
            $type = strtolower((string) $column['type_name']);
            $name = (string) $column['name'];
            $moved = $serverUtc
                ? in_array($type, ['datetime', 'timestamp'], true) && !in_array("{$table}.{$name}", self::UTC_DEFAULT_COLUMNS, true)
                : $type === 'datetime';
            if ($moved) {
                $columns[] = $name;
            }
        }

        return $columns;
    }

    /**
     * @description Moves the columns of one table: one UPDATE, a CASE per period of the zone.
     * @param string $table Table.
     * @param array<int, string> $columns Its columns of date and time.
     * @param string $zone Zone of the installation.
     * @param int $direction -1 local → UTC, +1 UTC → local.
     * @param bool $sqlite SQLite (its own date arithmetic).
     * @return void
     */
    private function shiftTable(string $table, array $columns, string $zone, int $direction, bool $sqlite): void
    {
        $grammar = DB::connection()->getQueryGrammar();
        // one scan for the bounds of every column
        $bounds = (array) DB::table($table)->selectRaw(implode(', ', array_map(
            fn (string $column, int $i) => 'MIN(' . $grammar->wrap($column) . ") AS min{$i}, MAX(" . $grammar->wrap($column) . ") AS max{$i}",
            $columns, array_keys($columns)
        )))->first();
        $set = [];
        foreach ($columns as $i => $column) {
            $min = $bounds["min{$i}"] ?? null;
            $max = $bounds["max{$i}"] ?? null;
            if ($min === null || $max === null) {
                continue;
            }
            $wrapped = $grammar->wrap($column);
            $cases = [];
            foreach ($this->periods($zone, (string) $min, (string) $max, $direction) as [$from, $to, $seconds]) {
                $cases[] = "WHEN {$wrapped} >= '{$from}' AND {$wrapped} < '{$to}' THEN " . $this->plus($wrapped, $seconds, $sqlite);
            }
            if ($cases !== []) {
                $set[] = "{$wrapped} = CASE " . implode(' ', $cases) . " ELSE {$wrapped} END";
            }
        }
        if ($set === []) {
            return;
        }
        // the bounds and seconds come from the time zone database - never input
        $update = 'UPDATE ' . $grammar->wrapTable($table) . ' SET ' . implode(', ', $set);
        if (!Schema::hasColumn($table, 'id')) {
            DB::statement($update);
            return;
        }
        $ids = DB::table($table)->selectRaw('MIN(id) AS first, MAX(id) AS last')->first();
        if (!is_numeric($ids->first ?? null)) {
            DB::statement($update);
            return;
        }
        for ($from = (int) $ids->first; $from <= (int) $ids->last; $from += self::BATCH) {
            DB::statement($update . ' WHERE id >= ? AND id < ?', [$from, $from + self::BATCH]);
        }
    }

    /**
     * @description Periods of the same offset covering the values, as ranges of the stored clock
     *   (local for up, UTC for down) with the seconds to add - summer before winter (the doubled
     *   autumn hour is summer time).
     * @param string $zone Zone of the installation.
     * @param string $min Earliest stored value.
     * @param string $max Latest stored value.
     * @param int $direction -1 local → UTC, +1 UTC → local.
     * @return array<int, array{0: string, 1: string, 2: int}> [from, to, seconds]
     */
    private function periods(string $zone, string $min, string $max, int $direction): array
    {
        $from = Carbon::parse($min, 'UTC')->subDays(2)->getTimestamp();
        $to = Carbon::parse($max, 'UTC')->addDays(2)->getTimestamp();
        $transitions = (new DateTimeZone($zone))->getTransitions($from, $to) ?: [];
        $periods = [];
        foreach ($transitions as $index => $transition) {
            $start = $index === 0 ? $from : (int) $transition['ts'];
            $end = isset($transitions[$index + 1]) ? (int) $transitions[$index + 1]['ts'] : $to;
            $offset = (int) $transition['offset'];
            if ($end <= $start || $offset === 0) {
                continue;
            }
            // up: the stored clock is local (UTC + offset); down: it is UTC
            $shift = $direction < 0 ? $offset : 0;
            $periods[] = [gmdate('Y-m-d H:i:s', $start + $shift), gmdate('Y-m-d H:i:s', $end + $shift), $direction * $offset];
        }

        return $periods;
    }

    /**
     * @description SQL of a time plus seconds.
     * @param string $column Wrapped column.
     * @param int $seconds Seconds (negative to subtract).
     * @param bool $sqlite SQLite.
     * @return string
     */
    private function plus(string $column, int $seconds, bool $sqlite): string
    {
        return $sqlite
            ? "datetime({$column}, '" . sprintf('%+d', $seconds) . " seconds')"
            : "DATE_ADD({$column}, INTERVAL {$seconds} SECOND)";
    }

    /**
     * @description The values of times in the history of records: up - "Y-m-d H:i:s" (local) → ISO
     *   8601 UTC as the API writes it (AppTime::api, "…T20:15:00.000000Z"); down - ISO UTC → local
     *   "Y-m-d H:i:s".
     * @param string $zone Zone of the installation.
     * @param int $direction -1 up, +1 down.
     * @return void
     */
    private function shiftHistory(string $zone, int $direction): void
    {
        DB::table('core_record_history')->select(['id', 'changes'])->orderBy('id')->chunkById(500, function ($rows) use ($zone, $direction) {
            foreach ($rows as $row) {
                $changes = json_decode((string) $row->changes, true);
                if (!is_array($changes)) {
                    continue;
                }
                $changed = false;
                foreach ($changes as $index => $change) {
                    foreach (['old', 'new'] as $side) {
                        $value = $change[$side] ?? null;
                        $moved = is_string($value) ? $this->historyValue($value, $zone, $direction) : null;
                        if ($moved !== null) {
                            $changes[$index][$side] = $moved;
                            $changed = true;
                        }
                    }
                }
                if ($changed) {
                    DB::table('core_record_history')->where('id', $row->id)->update(['changes' => json_encode($changes, JSON_UNESCAPED_UNICODE)]);
                }
            }
        });
    }

    /**
     * @description One value of the history moved, or null when it is not a time of that form.
     * @param string $value Stored value.
     * @param string $zone Zone of the installation.
     * @param int $direction -1 up, +1 down.
     * @return string|null
     */
    private function historyValue(string $value, string $zone, int $direction): ?string
    {
        if ($direction < 0) {
            return preg_match(self::NAIVE_TIME, $value) === 1
                ? Carbon::createFromFormat('Y-m-d H:i:s', $value, $zone)->utc()->format('Y-m-d\\TH:i:s.u\\Z')
                : null;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+Z|Z|\+00:00)$/', $value) === 1
            ? Carbon::parse($value)->setTimezone($zone)->format('Y-m-d H:i:s')
            : null;
    }
};
