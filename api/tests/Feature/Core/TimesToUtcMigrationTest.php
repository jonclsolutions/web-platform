<?php

/**
 * @file TimesToUtcMigrationTest.php
 * @path api/tests/Feature/Core/TimesToUtcMigrationTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The migration 2026_12_04_000000_times_to_utc (issue #86): every stored time moves
 *   from the zone of the installation to UTC - winter -1 h, summer -2 h, the doubled autumn hour
 *   as summer time, the missing spring hour as it is; a column only filled by the database
 *   (UTC already) and a column of a date only stay; the times in the history of records become
 *   ISO UTC; down() returns everything; an installation in UTC or another database changes nothing.
 * @dependencies Tests\TestCase, the migration file.
 */

namespace Tests\Feature\Core;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @description Local times of the installation → UTC.
 */
class TimesToUtcMigrationTest extends TestCase
{
    /**
     * @description A row of the core log at a local time.
     * @param string $at Stored time.
     * @return int Id.
     */
    private function log(string $at): int
    {
        return DB::table('core_logs')->insertGetId([
            'created_at' => $at, 'origin' => 'x', 'event_type' => 'update', 'module' => 'M', 'description' => 'd',
            'user_id_plain' => '0', 'user_plain' => 's',
        ]);
    }

    /**
     * @description Stored value of a column.
     * @param string $table Table.
     * @param int $id Row id.
     * @param string $column Column.
     * @return mixed
     */
    private function value(string $table, int $id, string $column = 'created_at'): mixed
    {
        return DB::table($table)->where('id', $id)->value($column);
    }

    /**
     * @description up() moves the local times to UTC, down() returns them.
     * @input core_logs at 2026-12-02 00:14, 2026-07-01 12:00, 2026-10-25 02:30 (doubled hour),
     *   2026-03-29 02:30 (missing hour); a permission created by the database at 2026-12-01 10:00;
     *   a calendar event of the day 2026-12-02 created 2026-12-02 00:14; a history entry created
     *   2026-07-01 12:00 with activated_at null → 2026-12-02 00:14:00 and a text that is no time.
     * @output 2026-12-01 23:14, 2026-07-01 10:00, 2026-10-25 00:30, 2026-03-29 02:30; the permission
     *   and the day kept, the event created 2026-12-01 23:14; the entry 10:00, new
     *   '2026-12-01T23:14:00.000000Z', null and the text kept; after down() the original values
     *   (the time of the missing hour, which cannot exist, as 04:30).
     */
    public function test_local_times_move_to_utc_and_back(): void
    {
        $logs = array_map(fn (string $at) => $this->log($at), ['2026-12-02 00:14:00', '2026-07-01 12:00:00', '2026-10-25 02:30:00', '2026-03-29 02:30:00']);
        $permission = DB::table('core_permissions')->insertGetId(['permission_key' => 'x-test', 'created_at' => '2026-12-01 10:00:00']);
        $userId = $this->user()->id;
        $event = DB::table('core_calendar_events')->insertGetId(['user_id' => $userId, 'date' => '2026-12-02', 'title' => 'T', 'is_done' => 0, 'created_at' => '2026-12-02 00:14:00', 'updated_at' => '2026-12-02 00:14:00']);
        $changes = [['field' => 'activated_at', 'old' => null, 'new' => '2026-12-02 00:14:00'], ['field' => 'note', 'old' => 'a', 'new' => 'b 2026-12-02 00:14:00']];
        $entry = DB::table('core_record_history')->insertGetId(['record_type' => 'user', 'record_id' => 1, 'event' => 'updated', 'changes' => json_encode($changes),
            'actor_type' => 'system', 'actor_label' => 'system', 'created_at' => '2026-07-01 12:00:00']);
        $snapshot = fn () => [
            array_map(fn (int $id) => $this->value('core_logs', $id), $logs),
            $this->value('core_permissions', $permission),
            [$this->value('core_calendar_events', $event, 'date'), $this->value('core_calendar_events', $event)],
            [$this->value('core_record_history', $entry), json_decode((string) $this->value('core_record_history', $entry, 'changes'), true)],
        ];
        $before = $snapshot();

        $migration = require base_path('database/migrations/2026_12_04_000000_times_to_utc.php');
        $migration->up();

        $this->assertSame(['2026-12-01 23:14:00', '2026-07-01 10:00:00', '2026-10-25 00:30:00', '2026-03-29 02:30:00'], $snapshot()[0]);
        $this->assertSame('2026-12-01 10:00:00', $snapshot()[1]);
        $this->assertSame(['2026-12-02', '2026-12-01 23:14:00'], $snapshot()[2]);
        [$created, $moved] = $snapshot()[3];
        $this->assertSame('2026-07-01 10:00:00', $created);
        $this->assertSame([null, '2026-12-01T23:14:00.000000Z'], [$moved[0]['old'], $moved[0]['new']]);
        $this->assertSame('b 2026-12-02 00:14:00', $moved[1]['new']);

        $migration->down();
        // the missing spring hour cannot have been written - it is not taken back exactly (UTC 02:30 = 04:30)
        $before[0][3] = '2026-03-29 04:30:00';
        $this->assertSame($before, $snapshot());
    }

    /**
     * @description An installation in UTC and another database change nothing.
     * @input A log row 2026-12-02 00:14; display_timezone UTC; then Prague with a connection
     *   reporting the driver 'pgsql'.
     * @output The row unchanged both times.
     */
    public function test_nothing_moves_in_utc_or_on_another_database(): void
    {
        $id = $this->log('2026-12-02 00:14:00');
        $migration = require base_path('database/migrations/2026_12_04_000000_times_to_utc.php');

        config(['app.display_timezone' => 'UTC']);
        $migration->up();
        $this->assertSame('2026-12-02 00:14:00', $this->value('core_logs', $id));

        config(['app.display_timezone' => 'Europe/Prague']);
        $connection = DB::connection();
        $property = new \ReflectionProperty($connection, 'config');
        $config = $property->getValue($connection);
        $property->setValue($connection, ['driver' => 'pgsql'] + $config);
        try {
            $migration->up();
        } finally {
            $property->setValue($connection, $config);
        }
        $this->assertSame('2026-12-02 00:14:00', $this->value('core_logs', $id));
    }

    /**
     * @description A migration stopped in the middle continues (U6): a table noted as finished in
     *   the helper table is not moved again; the helper table is gone at the end; a long table moves
     *   in batches (ids far apart).
     * @input Log rows id 1 and id 25 000 at 2026-12-02 00:14; the helper table noting core_logs
     *   finished; a calendar event created 2026-12-02 00:14; up().
     * @output The log rows unchanged; the event 2026-12-01 23:14; no helper table. Then without the
     *   note: both log rows 2026-12-01 23:14.
     */
    public function test_a_stopped_migration_continues(): void
    {
        $first = $this->log('2026-12-02 00:14:00');
        $far = DB::table('core_logs')->insertGetId(['id' => 25000, 'created_at' => '2026-12-02 00:14:00', 'origin' => 'x', 'event_type' => 'update',
            'module' => 'M', 'description' => 'd', 'user_id_plain' => '0', 'user_plain' => 's']);
        $event = DB::table('core_calendar_events')->insertGetId(['user_id' => $this->user()->id, 'date' => '2026-12-02', 'title' => 'T', 'is_done' => 0,
            'created_at' => '2026-12-02 00:14:00', 'updated_at' => '2026-12-02 00:14:00']);
        \Illuminate\Support\Facades\Schema::create('utc_migration_progress', function ($table) {
            $table->string('table_name', 191);
            $table->smallInteger('direction');
        });
        DB::table('utc_migration_progress')->insert(['table_name' => 'core_logs', 'direction' => -1]);
        $migration = require base_path('database/migrations/2026_12_04_000000_times_to_utc.php');

        $migration->up();
        $this->assertSame(['2026-12-02 00:14:00', '2026-12-02 00:14:00'], [$this->value('core_logs', $first), $this->value('core_logs', $far)]);
        $this->assertSame('2026-12-01 23:14:00', $this->value('core_calendar_events', $event));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('utc_migration_progress'));

        DB::table('core_calendar_events')->delete();
        $migration->up();
        $this->assertSame(['2026-12-01 23:14:00', '2026-12-01 23:14:00'], [$this->value('core_logs', $first), $this->value('core_logs', $far)]);
    }

    /**
     * @description The end of validity of the old coupons (typed as a day = 00:00 of the last day)
     *   moves to 23:59:59 of that day of the installation; another time stays; down() returns (U5).
     * @input Coupons valid_until 2026-12-30 23:00 UTC (= 31. 12. 00:00 Prague) and 2026-12-31 10:00
     *   UTC; up(); down().
     * @output 2026-12-31 22:59:59 and 10:00 kept; after down() 2026-12-30 23:00 again.
     */
    public function test_coupons_valid_through_their_last_day(): void
    {
        $base = ['discount_type' => 'fixed', 'discount_value' => 5, 'applies_to' => 'all', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()];
        $day = DB::table('shop_coupons')->insertGetId($base + ['code' => 'DAY', 'valid_until' => '2026-12-30 23:00:00']);
        $time = DB::table('shop_coupons')->insertGetId($base + ['code' => 'TIME', 'valid_until' => '2026-12-31 10:00:00']);
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_04_000001_coupon_validity_to_end_of_day.php');

        $migration->up();
        $this->assertSame(['2026-12-31 22:59:59', '2026-12-31 10:00:00'], [$this->value('shop_coupons', $day, 'valid_until'), $this->value('shop_coupons', $time, 'valid_until')]);
        $migration->down();
        $this->assertSame('2026-12-30 23:00:00', $this->value('shop_coupons', $day, 'valid_until'));
    }
}
