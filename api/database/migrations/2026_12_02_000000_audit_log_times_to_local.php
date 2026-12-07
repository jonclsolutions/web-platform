<?php
/**
 * @file 2026_12_02_000000_audit_log_times_to_local.php
 * @path api/database/migrations/2026_12_02_000000_audit_log_times_to_local.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Moves the times of the existing rows of every audit log (core_logs and the log of
 *   each installed application) from UTC to the time zone of the application. Until now
 *   `created_at` came from the default of the database (CURRENT_TIMESTAMP) - UTC in the MariaDB
 *   container and in SQLite - while the application reads the column in its own zone
 *   (config app.timezone, Europe/Prague): Core → Logy showed every event 1 hour (in summer 2
 *   hours) early and the filter of a day missed the events after midnight. From now on the
 *   application writes the time itself (AuditLog::booted()).
 * @note Only when the database wrote UTC (SQLite always; MySQL / MariaDB when its session time is
 *   UTC) - a database already running in another zone is left alone. The rows of the application
 *   log (DatabaseLogHandler, event types `log_…`) always had the time of the application - kept.
 *   The shift follows the summer time: one UPDATE per period of the same offset, the latest
 *   first (a moved row is never moved again). Only the rows that exist when it starts.
 * @note down() changes nothing - the old times were wrong.
 * @note Since issue #86 (2026_12_04_000000_times_to_utc) the application works in UTC: the zone of
 *   the installation is app.display_timezone and the session of the database is +00:00 - the check
 *   of the server asks for its own zone (`SET time_zone = DEFAULT`). An installation updated across
 *   both migrations gets its rows local here and UTC again in the next one.
 * @dependencies AppRegistry (log models of the installed applications), CoreLog.
 */

use App\Models\Core\CoreLog;
use App\Support\Apps\AppRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Moves the times (see the file description).
     * @return void
     */
    public function up(): void
    {
        if (!$this->databaseWroteUtc()) {
            return;
        }
        foreach ($this->tables() as $table) {
            $this->shift($table, (string) config('app.display_timezone', config('app.timezone', 'UTC')));
        }
    }

    /**
     * @description Nothing to undo (the old times were wrong).
     * @return void
     */
    public function down(): void
    {
    }

    /**
     * @description The audit log tables that exist: the core log and the logs of the installed
     *   applications, each once.
     * @return array<int, string>
     */
    private function tables(): array
    {
        $models = [CoreLog::class];
        foreach (AppRegistry::installed() as $app) {
            $models[] = $app->logModel();
        }
        $tables = [];
        foreach ($models as $model) {
            $tables[] = (new $model())->getTable();
        }

        return array_values(array_filter(array_unique($tables), fn (string $table) => Schema::hasTable($table)));
    }

    /**
     * @description Whether CURRENT_TIMESTAMP of the database was UTC: SQLite always; MySQL /
     *   MariaDB when its session time equals UTC now; any other database - unknown, left alone.
     * @return bool
     */
    private function databaseWroteUtc(): bool
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            return true;
        }
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // the zone of the server, not of the session (+00:00 since issue #86)
            DB::statement('SET time_zone = DEFAULT');
            try {
                return (int) DB::selectOne('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW()) AS diff')->diff === 0;
            } finally {
                DB::statement("SET time_zone = '+00:00'");
            }
        }

        return false;
    }

    /**
     * @description Moves the UTC times of one table into the zone, period by period of the same
     *   offset (summer time), the latest period first.
     * @param string $table Audit log table.
     * @param string $zone Time zone of the application.
     * @return void
     */
    private function shift(string $table, string $zone): void
    {
        $lastId = DB::table($table)->max('id');
        $first = DB::table($table)->min('created_at');
        $last = DB::table($table)->max('created_at');
        if ($lastId === null || $first === null || $last === null) {
            return;
        }
        $from = Carbon::parse((string) $first, 'UTC')->subDay()->getTimestamp();
        $to = Carbon::parse((string) $last, 'UTC')->addDay()->getTimestamp();
        $transitions = (new \DateTimeZone($zone))->getTransitions($from, $to) ?: [];

        // periods [start, end) of one offset; the first transition is the state at $from
        $periods = [];
        foreach ($transitions as $index => $transition) {
            $start = $index === 0 ? $from : (int) $transition['ts'];
            $end = isset($transitions[$index + 1]) ? (int) $transitions[$index + 1]['ts'] : $to;
            if ($end > $start && (int) $transition['offset'] !== 0) {
                $periods[] = [$start, $end, (int) $transition['offset']];
            }
        }

        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        foreach (array_reverse($periods) as [$start, $end, $offset]) {
            // the offset is a whole number from the time zone database - never input
            $moved = $sqlite
                ? DB::raw("datetime(created_at, '" . sprintf('%+d', $offset) . " seconds')")
                : DB::raw('DATE_ADD(created_at, INTERVAL ' . $offset . ' SECOND)');
            DB::table($table)
                ->where('id', '<=', $lastId)
                ->where('created_at', '>=', gmdate('Y-m-d H:i:s', $start))
                ->where('created_at', '<', gmdate('Y-m-d H:i:s', $end))
                // `!` escapes the `_` on every database (MySQL and SQLite differ in the default)
                ->whereRaw("event_type NOT LIKE ? ESCAPE '!'", ['log!_%'])
                ->update(['created_at' => $moved]);
        }
    }
};
