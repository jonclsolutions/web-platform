<?php

/**
 * @file AuditLogTimeTest.php
 * @path api/tests/Feature/Core/AuditLogTimeTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The time of the audit log rows: the application writes it itself - in UTC since
 *   issue #86 - and an event after midnight of the installation is found by the filter of its
 *   day (the day of the person); the migration 2026_12_02 (the step before UTC) moves the existing
 *   UTC rows of every audit log into the zone of the installation (winter +1 h, summer +2 h, both
 *   sides of the switch), leaves the rows of the application log (`log_…`) and the rows added
 *   later.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @description AuditLog::booted() and the migration 2026_12_02_000000.
 */
class AuditLogTimeTest extends TestCase
{
    /**
     * @description A new row gets the time of the application in UTC: an event 14 minutes after
     *   midnight (Prague) is stored as 23:14 UTC of the day before and found by the filter of its
     *   day in Prague (header X-Timezone, else the installation), not by the day of New York; a time
     *   given on purpose is kept.
     * @input now 2026-12-02 00:14:00 Europe/Prague; a CoreLog row; GET core/logs?date_from=date_to=
     *   2026-12-02 without a header, with X-Timezone Europe/Prague, with America/New_York; a row with
     *   created_at 2026-11-30 08:00.
     * @output stored '2026-12-01 23:14:00'; found, found, not found; the given time kept.
     */
    public function test_a_new_row_has_the_time_of_the_application(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 00:14:00', 'Europe/Prague'));
        $log = CoreLog::create(['origin' => '10.0.0.1', 'event_type' => 'login_success', 'module' => 'Auth', 'description' => 'In', 'user_id_plain' => '0', 'user_plain' => 'a@x.cz']);

        $this->assertSame('2026-12-01 23:14:00', DB::table('core_logs')->where('id', $log->id)->value('created_at'));
        $this->signIn($this->userWith(['core-logs-view']));
        $day = fn (array $headers) => array_column($this->getJson('/api/core/logs?date_from=2026-12-02&date_to=2026-12-02', $headers)->json('data'), 'id');
        $this->assertContains($log->id, $day([]));
        $this->assertContains($log->id, $day(['X-Timezone' => 'Europe/Prague']));
        $this->assertNotContains($log->id, $day(['X-Timezone' => 'America/New_York']));

        $given = new CoreLog(['origin' => 'x', 'event_type' => 'update', 'module' => 'User', 'description' => 'd', 'user_id_plain' => '0', 'user_plain' => 's']);
        $given->created_at = Carbon::parse('2026-11-30 08:00:00');
        $given->save();
        $this->assertSame('2026-11-30 08:00:00', DB::table('core_logs')->where('id', $given->id)->value('created_at'));
    }

    /**
     * @description The migration moves the UTC rows of every audit log into the zone: winter +1 h,
     *   summer +2 h, the last second before and the first after the switch to summer time; the
     *   rows of the application log stay; a table of an application too; an empty table and the
     *   repeated down() change nothing.
     * @input core_logs: 2026-12-01 23:14:00, 2026-07-01 10:00:00, 2026-03-29 00:59:59,
     *   2026-03-29 01:00:00 (UTC), a log_error row 2026-12-01 23:30:00; the log of any installed
     *   application (the core depends on none): 2026-01-10 12:00:00; up(); down().
     * @output 2026-12-02 00:14:00, 2026-07-01 12:00:00, 2026-03-29 01:59:59, 2026-03-29 03:00:00,
     *   the log_error row unchanged; 2026-01-10 13:00:00.
     */
    public function test_the_migration_moves_the_old_rows(): void
    {
        $row = fn (string $table, string $at, string $type = 'update') => DB::table($table)->insertGetId([
            'created_at' => $at, 'origin' => 'x', 'event_type' => $type, 'module' => 'M', 'description' => 'd',
            'user_id_plain' => '0', 'user_plain' => 's',
        ]);
        $ids = [
            $row('core_logs', '2026-12-01 23:14:00'),
            $row('core_logs', '2026-07-01 10:00:00'),
            $row('core_logs', '2026-03-29 00:59:59'),
            $row('core_logs', '2026-03-29 01:00:00'),
        ];
        $kept = $row('core_logs', '2026-12-01 23:30:00', 'log_error');
        $appTable = collect(\App\Support\Apps\AppRegistry::installed())
            ->map(fn ($manifest) => (new ($manifest->logModel())())->getTable())
            ->first(fn (string $table) => \Illuminate\Support\Facades\Schema::hasTable($table));
        $app = $appTable ? $row($appTable, '2026-01-10 12:00:00') : null;

        $migration = require base_path('database/migrations/2026_12_02_000000_audit_log_times_to_local.php');
        $migration->up();
        $migration->down();

        $this->assertSame(
            ['2026-12-02 00:14:00', '2026-07-01 12:00:00', '2026-03-29 01:59:59', '2026-03-29 03:00:00'],
            array_map(fn (int $id) => DB::table('core_logs')->where('id', $id)->value('created_at'), $ids)
        );
        $this->assertSame('2026-12-01 23:30:00', DB::table('core_logs')->where('id', $kept)->value('created_at'));
        if ($appTable) {
            $this->assertSame('2026-01-10 13:00:00', DB::table($appTable)->where('id', $app)->value('created_at'));
        }
    }

    /**
     * @description The application works in UTC; the zone of the installation comes from
     *   APP_TIMEZONE (default Europe/Prague) as display_timezone and schedule_timezone: an
     *   installation in Madrid in summer stores UTC all the same.
     * @input config/app.php; the configs; display_timezone Europe/Madrid with now 2026-07-01 10:00 UTC.
     * @output 'timezone' => 'UTC' and env('APP_TIMEZONE', 'Europe/Prague') ×2 in the config; UTC,
     *   Europe/Prague, Europe/Prague in the tests; the nightly tasks by the clock of Prague;
     *   stored '2026-07-01 10:00:00'.
     */
    public function test_the_zone_comes_from_the_env(): void
    {
        $file = (string) file_get_contents(config_path('app.php'));
        $this->assertStringContainsString("'timezone' => 'UTC'", $file);
        $this->assertStringContainsString("'display_timezone' => env('APP_TIMEZONE', 'Europe/Prague')", $file);
        $this->assertStringContainsString("'schedule_timezone' => env('APP_TIMEZONE', 'Europe/Prague')", $file);
        $this->assertSame(['UTC', 'Europe/Prague', 'Europe/Prague'], [config('app.timezone'), config('app.display_timezone'), config('app.schedule_timezone')]);
        $this->assertSame(['Europe/Prague'], array_values(array_unique(array_map(fn ($event) => (string) $event->timezone, app(\Illuminate\Console\Scheduling\Schedule::class)->events()))));

        config(['app.display_timezone' => 'Europe/Madrid']);
        $this->travelTo(Carbon::parse('2026-07-01 10:00:00', 'UTC'));
        $log = CoreLog::create(['origin' => 'x', 'event_type' => 'update', 'module' => 'M', 'description' => 'd', 'user_id_plain' => '0', 'user_plain' => 's']);
        $this->assertSame('2026-07-01 10:00:00', DB::table('core_logs')->where('id', $log->id)->value('created_at'));
    }

    /**
     * @description A database that did not write UTC is left alone (the session time of MySQL /
     *   MariaDB differs from UTC, another driver): nothing moves; neither on an application in UTC.
     * @input A row 2026-12-01 23:14:00; the migration with a connection reporting the driver
     *   'pgsql'; an installation in UTC (display_timezone).
     * @output The row unchanged both times.
     */
    public function test_a_database_in_another_zone_is_left_alone(): void
    {
        $id = DB::table('core_logs')->insertGetId([
            'created_at' => '2026-12-01 23:14:00', 'origin' => 'x', 'event_type' => 'update', 'module' => 'M',
            'description' => 'd', 'user_id_plain' => '0', 'user_plain' => 's',
        ]);
        $migration = require base_path('database/migrations/2026_12_02_000000_audit_log_times_to_local.php');

        $connection = DB::connection();
        $driver = new \ReflectionProperty($connection, 'config');
        $config = $driver->getValue($connection);
        $driver->setValue($connection, ['driver' => 'pgsql'] + $config);
        try {
            $migration->up();
        } finally {
            $driver->setValue($connection, $config);
        }
        $this->assertSame('2026-12-01 23:14:00', DB::table('core_logs')->where('id', $id)->value('created_at'));

        config(['app.display_timezone' => 'UTC']);
        $migration->up();
        $this->assertSame('2026-12-01 23:14:00', DB::table('core_logs')->where('id', $id)->value('created_at'));
    }
}
