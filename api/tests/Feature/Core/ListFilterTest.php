<?php

/**
 * @file ListFilterTest.php
 * @path api/tests/Feature/Core/ListFilterTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the conditions of the filter builder (App\Support\Http\ListFilter,
 *   filter audit 2026-11-30) on the core lists: how conditions combine (= of one field = any of
 *   the values, everything else AND), each operator, escaped LIKE wildcards, refused conditions
 *   (422) and every field of the core lists with every operator of its type.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers), Tests\Support\ChecksListFilters.
 */

namespace Tests\Feature\Core;

use App\Http\Controllers\Api\Core\CoreExternalLinkController;
use App\Http\Controllers\Api\Core\CoreLogController;
use App\Http\Controllers\Api\Core\CoreSecurityEventController;
use App\Http\Controllers\Api\UserController;
use App\Models\Core\CoreSecurityEvent;
use Tests\Support\ChecksListFilters;
use Tests\TestCase;

/**
 * @description Conditions of the filter builder on the core lists.
 */
class ListFilterTest extends TestCase
{
    use ChecksListFilters;

    /**
     * @description IDs of the account list for the given conditions.
     * @param array $conditions [field, operator, value] ...
     * @return int[]
     */
    private function accountIds(array $conditions): array
    {
        $ids = $this->getJson($this->withConditions('/api/core/users?per_page=100', $conditions))
            ->assertOk()->json('data.*.id');
        sort($ids);

        return $ids;
    }

    /**
     * @description "=" twice on one field = any of the values; a different field narrows (AND);
     *   "≠" keeps the others; "contains" treats `_` as a plain character; "begins with"; numbers.
     * @input Accounts: active a_b@x.cz (role Editor), blocked axb@x.cz, pending zed@x.cz; sysadmin.
     * @output state = active OR blocked → both; + role = Editor → only a_b; state ≠ blocked → no axb;
     *   e-mail contains "a_b" → only a_b (not axb); begins with "zed" → zed; id > zed's id → none of the three.
     */
    public function test_conditions_combine_as_the_builder_shows(): void
    {
        $admin = $this->signIn($this->sysadmin());
        $editor = $this->role('Editor');
        $ab = $this->user(['user_email' => 'a_b@x.cz'], $editor);
        $axb = $this->user(['user_email' => 'axb@x.cz', 'is_blocked' => true]);
        $zed = $this->user(['user_email' => 'zed@x.cz', 'activated_at' => null]);

        $either = $this->accountIds([['status', 'eq', 'active'], ['status', 'eq', 'blocked']]);
        $this->assertContains($ab->id, $either);
        $this->assertContains($axb->id, $either);
        $this->assertNotContains($zed->id, $either);

        $this->assertSame([$ab->id], $this->accountIds([['status', 'eq', 'active'], ['status', 'eq', 'blocked'], ['role_id', 'eq', (string) $editor->id]]));
        $this->assertNotContains($axb->id, $this->accountIds([['status', 'ne', 'blocked']]));
        $this->assertSame([$ab->id], $this->accountIds([['user_email', 'contains', 'a_b']]));
        $this->assertSame([$zed->id], $this->accountIds([['user_email', 'starts', 'zed']]));
        $this->assertSame([$admin->id, $ab->id, $axb->id], $this->accountIds([['id', 'lt', (string) $zed->id]]));
        $this->assertNotContains($ab->id, $this->accountIds([['role_id', 'ne', (string) $editor->id]]));
    }

    /**
     * @description Conditions that cannot be applied are refused with 422 on `conditions`.
     * @input Not JSON; an object; 21 conditions; unknown field; operator of another type (> on a
     *   text); a text where a number belongs; 31. 2.; a value of 201 characters; a choice outside
     *   its values; no value.
     * @output 422 errors.conditions each time.
     */
    public function test_invalid_conditions_are_refused(): void
    {
        $this->signIn($this->sysadmin());
        $bad = [
            '/api/core/users?conditions=nope',
            '/api/core/users?conditions=' . rawurlencode('{"f":"id","o":"eq","v":"1"}'),
            $this->withConditions('/api/core/users', array_fill(0, 21, ['id', 'eq', '1'])),
            $this->withConditions('/api/core/users', [['user_password_hash', 'eq', 'x']]),
            $this->withConditions('/api/core/users', [['user_email', 'gt', 'a']]),
            $this->withConditions('/api/core/users', [['id', 'eq', 'abc']]),
            $this->withConditions('/api/core/security_events', [['last_seen_at', 'eq', '2026-02-31']]),
            $this->withConditions('/api/core/users', [['full_name', 'contains', str_repeat('x', 201)]]),
            $this->withConditions('/api/core/users', [['status', 'eq', 'deleted']]),
            '/api/core/users?conditions=' . rawurlencode('[{"f":"id","o":"eq"}]'),
        ];
        foreach ($bad as $url) {
            $this->getJson($url)->assertStatus(422)->assertJsonValidationErrors(['conditions']);
        }
    }

    /**
     * @description Security events by day and IP: the day of "last seen" with ≥ / =, the IP equal
     *   (not "contains" - 10.0.0.1 is not 10.0.0.10).
     * @input Events of 10.0.0.1 (1. 11.) and 10.0.0.10 (5. 11.); ip = 10.0.0.1; last seen ≥ 3. 11.
     * @output [10.0.0.1]; [10.0.0.10].
     */
    public function test_security_events_by_day_and_exact_ip(): void
    {
        $this->signIn($this->sysadmin());
        foreach ([['10.0.0.1', '2026-11-01 10:00:00'], ['10.0.0.10', '2026-11-05 10:00:00']] as [$ip, $at]) {
            CoreSecurityEvent::create(['event_type' => 'scan_probe', 'severity' => 'warning', 'ip_address' => $ip, 'status' => 'new',
                'occurrences' => 1, 'first_seen_at' => $at, 'last_seen_at' => $at, 'fingerprint' => md5($ip)]);
        }
        $ips = fn (array $c) => $this->getJson($this->withConditions('/api/core/security_events', $c))->assertOk()->json('data.*.ip_address');

        $this->assertSame(['10.0.0.1'], $ips([['ip_address', 'eq', '10.0.0.1']]));
        $this->assertSame(['10.0.0.10'], $ips([['last_seen_at', 'gte', '2026-11-03']]));
    }

    /**
     * @description A day of a moment column is the day of the person (issue #86 - the database
     *   keeps UTC): events last seen 2. 11. 23:30 UTC (= 3. 11. 00:30 Prague) and 3. 11. 22:30 UTC
     *   (= 3. 11. 23:30 Prague, 17:30 New York); every operator of a day.
     * @input = 3. 11. (Prague, the installation); = 3. 11. with X-Timezone America/New_York;
     *   > 2. 11.; ≥ 3. 11.; < 3. 11.; ≤ 2. 11. (Prague).
     * @output [A, B]; [B]; [A, B]; [A, B]; []; [].
     */
    public function test_days_of_moments_in_the_zone_of_the_person(): void
    {
        $this->signIn($this->sysadmin());
        foreach ([['10.0.0.1', '2026-11-02 23:30:00'], ['10.0.0.2', '2026-11-03 22:30:00']] as [$ip, $at]) {
            CoreSecurityEvent::create(['event_type' => 'scan_probe', 'severity' => 'warning', 'ip_address' => $ip, 'status' => 'new',
                'occurrences' => 1, 'first_seen_at' => $at, 'last_seen_at' => $at, 'fingerprint' => md5($ip)]);
        }
        $ips = function (array $c, array $headers = []) {
            $ips = $this->getJson($this->withConditions('/api/core/security_events', $c), $headers)->assertOk()->json('data.*.ip_address');
            sort($ips);

            return $ips;
        };

        $this->assertSame(['10.0.0.1', '10.0.0.2'], $ips([['last_seen_at', 'eq', '2026-11-03']]));
        $this->assertSame(['10.0.0.2'], $ips([['last_seen_at', 'eq', '2026-11-03']], ['X-Timezone' => 'America/New_York']));
        $this->assertSame(['10.0.0.1', '10.0.0.2'], $ips([['last_seen_at', 'gt', '2026-11-02']]));
        $this->assertSame(['10.0.0.1', '10.0.0.2'], $ips([['last_seen_at', 'gte', '2026-11-03']]));
        $this->assertSame([], $ips([['last_seen_at', 'lt', '2026-11-03']]));
        $this->assertSame([], $ips([['last_seen_at', 'lte', '2026-11-02']]));
    }

    /**
     * @description Every field of the core lists with every operator of its type answers 200;
     *   each field the admin page offers is declared.
     * @input Sysadmin; accounts, security events, own external links, core log.
     * @output 200 for every field × operator; the fields of the pages declared.
     */
    public function test_every_field_of_the_core_lists(): void
    {
        $this->signIn($this->sysadmin());
        $this->assertEveryListCondition('/api/core/users', UserController::class, ['id', 'full_name', 'user_email', 'role_id', 'status']);
        $this->assertEveryListCondition('/api/core/security_events', CoreSecurityEventController::class, ['id', 'event_type', 'severity', 'status', 'ip_address', 'last_seen_at']);
        $this->assertEveryListCondition('/api/core/external_links', CoreExternalLinkController::class, ['id', 'name', 'url']);
        $this->assertEveryListCondition('/api/core/logs', CoreLogController::class, ['id', 'event_type', 'module', 'user_plain', 'origin', 'created_at']);
    }
}
