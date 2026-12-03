<?php

/**
 * @file ReportDataTest.php
 * @path api/tests/Feature/Core/ReportDataTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the data of the admin charts and reports (RespondsWithReport):
 *   a list with `export=report` answers only the chart columns and the date field (no personal
 *   data), booleans as 1 / 0, the chosen fields, the period in whole days (also on lists that
 *   had no period filter before), an invalid period is refused.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @description `export=report` on /api/core/users, /api/core/logs, /api/core/security_events.
 */
class ReportDataTest extends TestCase
{
    /**
     * @description Only the chart columns and the date - no e-mail, name or other data of the
     *   account; booleans as 1 / 0; `fields` narrows the columns (unknown names ignored).
     * @input Accounts manager (blocked, 2FA) and one more; GET core/users?export=report; then
     *   fields=is_blocked,email,nope.
     * @output Every row has exactly created_at, is_blocked, enable_2fa, two_fa_forced_by_admin;
     *   the blocked one has is_blocked 1; with fields only created_at + is_blocked.
     */
    public function test_answers_only_the_chart_columns(): void
    {
        $viewer = $this->userWith(['core-administrators-view']);
        $other = $this->user();
        DB::table('users')->where('id', $other->id)->update(['is_blocked' => 1, 'enable_2fa' => 1]);
        $this->signIn($viewer);

        $rows = $this->getJson('/api/core/users?no_pagination=true&export=report')->assertOk()->json('data');
        foreach ($rows as $row) {
            $this->assertSame(['created_at', 'is_blocked', 'enable_2fa', 'two_fa_forced_by_admin'], array_keys($row));
        }
        $this->assertContains(1, array_column($rows, 'is_blocked'));
        $this->assertNotContains(true, array_column($rows, 'is_blocked'), 'booleans come as 1 / 0');
        $this->assertStringNotContainsString($other->user_email, json_encode($rows));

        $rows = $this->getJson('/api/core/users?no_pagination=true&export=report&fields=is_blocked,email,nope')->assertOk()->json('data');
        $this->assertSame(['created_at', 'is_blocked'], array_keys($rows[0]));
    }

    /**
     * @description The period counts whole days (the last day included) of the person (the zone
     *   of the installation here; the database keeps UTC, issue #86) on a list that had no period
     *   filter; without a period all rows; an invalid period is refused.
     * @input Logs of 1. 6., 15. 6. 23:30 and 16. 6. 00:10 Prague (21:30 / 22:10 UTC);
     *   date_from=2026-06-15&date_to=2026-06-15; no period; date_to before date_from; a date-time.
     * @output One row (15. 6.) with event_type, module, created_at only; all three rows; 422; 422.
     */
    public function test_period_is_whole_days_and_validated(): void
    {
        foreach (['2026-06-01 10:00:00', '2026-06-15 21:30:00', '2026-06-15 22:10:00'] as $i => $at) {
            CoreLog::forceCreate(['event_type' => "type{$i}", 'module' => 'User', 'description' => 'x', 'origin' => '127.0.0.1',
                'user_plain' => 'someone@example.com', 'user_id_plain' => '0', 'created_at' => $at]);
        }
        $this->signIn($this->userWith(['core-logs-view']));

        $rows = $this->getJson('/api/core/logs?no_pagination=true&export=report&date_from=2026-06-15&date_to=2026-06-15')->assertOk()->json('data');
        $this->assertSame(['type1'], array_column($rows, 'event_type'));
        $this->assertSame(['created_at', 'event_type', 'module'], array_keys($rows[0]));
        $types = array_column($this->getJson('/api/core/logs?no_pagination=true&export=report&sort_by=created_at&sort_direction=asc')->json('data'), 'event_type');
        $this->assertSame(['type0', 'type1', 'type2'], array_values(array_filter($types, fn ($t) => str_starts_with($t, 'type'))));

        $this->getJson('/api/core/logs?no_pagination=true&export=report&date_from=2026-06-16&date_to=2026-06-01')->assertStatus(422);
        $this->getJson('/api/core/logs?no_pagination=true&export=report&date_from=' . urlencode('2026-06-01 10:00'))->assertStatus(422);
    }

    /**
     * @description Security events use their own date field (last_seen_at) for the period; the
     *   list filter with a date-time keeps working.
     * @input Events last seen 1. 6. 12:00 and 2. 6. 09:00; report date_to=2026-06-01; list
     *   date_to=2026-06-01 12:30:00.
     * @output Report: one row with last_seen_at, event_type, severity, status; list: one event.
     */
    public function test_security_events_use_last_seen_at(): void
    {
        foreach (['2026-06-01 12:00:00', '2026-06-02 09:00:00'] as $i => $at) {
            CoreSecurityEvent::create(['fingerprint' => hash('sha256', "r{$i}"), 'event_type' => 'login_failed', 'severity' => 'warning',
                'ip_address' => '10.0.0.1', 'occurrences' => 1, 'first_seen_at' => $at, 'last_seen_at' => $at, 'status' => 'new']);
        }
        $this->signIn($this->userWith(['core-security-view']));

        $rows = $this->getJson('/api/core/security_events?no_pagination=true&export=report&date_to=2026-06-01')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame(['last_seen_at', 'event_type', 'severity', 'status'], array_keys($rows[0]));
        $this->assertStringNotContainsString('10.0.0.1', json_encode($rows));
        $this->getJson('/api/core/security_events?date_to=' . urlencode('2026-06-01 12:30:00'))->assertJsonPath('meta.total', 1);
    }
}
