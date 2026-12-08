<?php

/**
 * @file DashboardTest.php
 * @path api/tests/Feature/Core/DashboardTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the shared dashboard endpoints (CoreDashboardController) with the
 *   source of the core (CoreDashboardSource): the metrics over time by day / week in the zone of
 *   the person with the previous period, the metrics in their sections and filtered by the
 *   permissions, different people, the share of consents, the filter of the log area, the rows
 *   of the system status hidden from a non-sysadmin, validation, and the
 *   presets `auth` / `changes` of the log list (the activity filters of a dashboard).
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts); the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Feature\Core;

use App\Models\AccountActivationToken;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Core\CoreSystemCheck;
use App\Models\Legal\CookieConsent;
use App\Support\Apps\AppRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * @description GET /api/core/dashboard/trends, GET /api/core/dashboard/attention, GET /api/core/logs?preset=.
 */
class DashboardTest extends TestCase
{
    /**
     * @description Freezes the clock.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
    }

    /**
     * @description Unfreezes the clock.
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description Writes one row of the core log at a moment (UTC).
     * @param string $type Event type.
     * @param string $at Moment "Y-m-d H:i:s" (UTC).
     * @param string $module Module of the row.
     * @param int|null $userId Account the row names as its record (a sign-in).
     * @return void
     */
    private function logRow(string $type, string $at, string $module = 'Auth', ?int $userId = null): void
    {
        // like AuthController: a sign-in names the account as its record, user_id stays empty
        CoreLog::query()->insert([
            'origin' => '10.0.0.1', 'event_type' => $type, 'module' => $module,
            'description' => "{$type} row", 'created_at' => $at,
            'affected_entity_type' => $userId ? 'User' : null, 'affected_entity_id' => $userId,
        ]);
    }

    /**
     * @description Metric of an answer by its key.
     * @param array<string, mixed> $data `data` of the trends answer.
     * @param string $key Key of the metric.
     * @return array<string, mixed>|null
     */
    private function metric(array $data, string $key): ?array
    {
        return collect($data['metrics'])->firstWhere('key', $key);
    }

    /**
     * @description The last 30 days by day end today in the zone of the person and are compared
     *   with the 30 days before; a login at 23:30 UTC is on the next day in Prague, on its own day
     *   in UTC; a row older than the two periods is not counted.
     * @input Sysadmin; logins 6. 12. 23:30 UTC, 7. 12. 08:00, 20. 11., 1. 11. (previous period),
     *   1. 10. (too old); one login_failed, one create; range 1m with X-Timezone Europe/Prague,
     *   then UTC.
     * @output from 2026-11-08, to 2026-12-07, previous 2026-10-09 – 2026-11-07, 30 labels by day;
     *   metrics in their sections (access, data, security, people) for the sysadmin; logins
     *   current [29] = 2, [12] = 1, sum 3, previous [23] = 1, sum 1; in UTC [28] = 1 and [29] = 1.
     */
    public function test_daily_metrics_follow_the_zone_of_the_person(): void
    {
        $this->signIn($this->sysadmin());
        $this->logRow('login_success', '2026-12-06 23:30:00');
        $this->logRow('login_success', '2026-12-07 08:00:00');
        $this->logRow('login_success', '2026-11-20 12:00:00');
        $this->logRow('login_success', '2026-11-01 12:00:00');
        $this->logRow('login_success', '2026-10-01 12:00:00');
        $this->logRow('login_failed', '2026-12-01 12:00:00');
        $this->logRow('create', '2026-12-02 12:00:00', 'Role');

        $data = $this->getJson('/api/core/dashboard/trends?module=core&range=1m', ['X-Timezone' => 'Europe/Prague'])->assertOk()->json('data');

        $this->assertSame(['core', '1m', 30, 'day', '2026-11-08', '2026-12-07', '2026-10-09', '2026-11-07'],
            [$data['module'], $data['range'], $data['days'], $data['bucket'], $data['from'], $data['to'], $data['previous_from'], $data['previous_to']]);
        $this->assertCount(30, $data['labels']);
        $this->assertSame(['2026-11-08', '2026-12-07'], [$data['labels'][0], $data['labels'][29]]);
        $this->assertSame(
            ['logins', 'active_users', 'failed_logins', 'changes', 'log_entries', 'exports', 'security_events', 'denied', 'errors', 'accounts', 'cookie_consents'],
            array_column($data['metrics'], 'key'),
        );
        $this->assertSame(['access', 'access', 'access', 'data', 'data', 'data', 'security', 'security', 'security', 'people', 'people'], array_column($data['metrics'], 'group'));

        $logins = $this->metric($data, 'logins');
        $this->assertSame([2, 1, 3, 1, 1, 'neutral'], [$logins['current'][29], $logins['current'][12], $logins['current_sum'], $logins['previous'][23], $logins['previous_sum'], $logins['tone']]);
        $this->assertSame([1, 'up_bad'], [$this->metric($data, 'failed_logins')['current_sum'], $this->metric($data, 'failed_logins')['tone']]);
        $this->assertSame(1, $this->metric($data, 'changes')['current_sum']);

        $utc = $this->getJson('/api/core/dashboard/trends?module=core&range=1m', ['X-Timezone' => 'UTC'])->assertOk()->json('data');
        $this->assertSame([1, 1, 3], [$this->metric($utc, 'logins')['current'][28], $this->metric($utc, 'logins')['current'][29], $this->metric($utc, 'logins')['current_sum']]);
    }

    /**
     * @description In a zone with a half-hour offset the moments are grouped by quarter of an
     *   hour, so the day boundary is exact.
     * @input Sysadmin; logins 6. 12. 18:15 UTC (23:45 in India) and 18:45 UTC (00:15 on 7. 12.);
     *   range 1m with X-Timezone Asia/Kolkata.
     * @output logins current [28] = 1 and [29] = 1.
     */
    public function test_half_hour_zone_splits_days_exactly(): void
    {
        $this->signIn($this->sysadmin());
        $this->logRow('login_success', '2026-12-06 18:15:00');
        $this->logRow('login_success', '2026-12-06 18:45:00');

        $logins = $this->metric($this->getJson('/api/core/dashboard/trends?module=core&range=1m', ['X-Timezone' => 'Asia/Kolkata'])->assertOk()->json('data'), 'logins');
        $this->assertSame([1, 1], [$logins['current'][28], $logins['current'][29]]);
    }

    /**
     * @description 3 and 6 months are counted by week (rolling buckets ending today); 3 months is
     *   the default.
     * @input Sysadmin; logins today and on 8. 9. (first day of 3m); no range, then range 6m.
     * @output default: range 3m, 91 days, bucket week, 13 labels from 2026-09-08, current [0] = 1
     *   and [12] = 1; 6m: 182 days, 26 labels, sum 2.
     */
    public function test_weekly_ranges(): void
    {
        $this->signIn($this->sysadmin());
        $this->logRow('login_success', '2026-12-07 08:00:00');
        $this->logRow('login_success', '2026-09-08 12:00:00');

        $data = $this->getJson('/api/core/dashboard/trends?module=core', ['X-Timezone' => 'Europe/Prague'])->assertOk()->json('data');
        $this->assertSame(['3m', 91, 'week', 13, '2026-09-08'], [$data['range'], $data['days'], $data['bucket'], count($data['labels']), $data['labels'][0]]);
        $this->assertSame([1, 1], [$this->metric($data, 'logins')['current'][0], $this->metric($data, 'logins')['current'][12]]);

        $half = $this->getJson('/api/core/dashboard/trends?module=core&range=6m', ['X-Timezone' => 'Europe/Prague'])->assertOk()->json('data');
        $this->assertSame([182, 26, 2], [$half['days'], count($half['labels']), $this->metric($half, 'logins')['current_sum']]);
    }

    /**
     * @description The whole history (`all`) is counted by calendar month of the zone of the
     *   person, from the first month with a record of any metric to today, without a previous
     *   period; a record older than ALL_MAX_MONTHS months is not counted; no record at all = only
     *   the current month.
     * @input Account with the log; logins 15. 3. 2025, 30. 11. 2026 23:30 UTC (= 1. 12. in Prague),
     *   7. 12. 2026 and 1. 1. 2016 (older than ten years); range all in Prague; then an account
     *   without any record of its metrics.
     * @output range all, bucket month, compare false, previous_from null, from 2025-03-01, to
     *   2026-12-07, 22 labels 2025-03-01 … 2026-12-01; logins current [0] = 1, [21] = 2, sum 3,
     *   previous all 0; the second: one label 2026-12-01.
     */
    public function test_all_time_by_month(): void
    {
        $this->signIn($this->userWith(['view-core', 'core-logs-view']));
        $this->logRow('login_success', '2025-03-15 10:00:00');
        $this->logRow('login_success', '2026-11-30 23:30:00');
        $this->logRow('login_success', '2026-12-07 08:00:00');
        $this->logRow('login_success', '2016-01-01 10:00:00');

        $data = $this->getJson('/api/core/dashboard/trends?module=core&range=all', ['X-Timezone' => 'Europe/Prague'])->assertOk()->json('data');
        $this->assertSame(['all', 'month', false, null, '2025-03-01', '2026-12-07'], [$data['range'], $data['bucket'], $data['compare'], $data['previous_from'], $data['from'], $data['to']]);
        $this->assertCount(22, $data['labels']);
        $this->assertSame(['2025-03-01', '2026-12-01'], [$data['labels'][0], $data['labels'][21]]);
        $logins = $this->metric($data, 'logins');
        $this->assertCount(22, $logins['current']);
        $this->assertSame([1, 2, 3, 0], [$logins['current'][0], $logins['current'][21], $logins['current_sum'], array_sum($logins['previous'])]);

        CoreLog::query()->delete();
        $empty = $this->getJson('/api/core/dashboard/trends?module=core&range=all', ['X-Timezone' => 'Europe/Prague'])->assertOk()->json('data');
        $this->assertSame(['2026-12-01'], $empty['labels']);
        $this->assertCount(1, $this->metric($empty, 'logins')['current']);
    }

    /**
     * @description Only the metrics of the pages the user may open (and the tab of the core);
     *   accounts bring the number of all accounts, security events the retention (90 days).
     * @input Account with view-core + core-logs-view; account with core-administrators-view
     *   without view-core; account with view-core + core-administrators-view + core-security-view.
     * @output the log metrics; []; [security_events (kept_days 90), accounts (total = all
     *   accounts)].
     */
    public function test_metrics_follow_permissions(): void
    {
        $this->signIn($this->userWith(['view-core', 'core-logs-view']));
        $logs = $this->getJson('/api/core/dashboard/trends?module=core')->assertOk()->json('data');
        $this->assertSame(['logins', 'active_users', 'failed_logins', 'changes', 'log_entries', 'exports', 'denied', 'errors'], array_column($logs['metrics'], 'key'));

        $this->signIn($this->userWith(['core-administrators-view']));
        $this->assertSame([], $this->getJson('/api/core/dashboard/trends?module=core')->assertOk()->json('data.metrics'));

        $this->signIn($this->userWith(['view-core', 'core-administrators-view', 'core-security-view']));
        $data = $this->getJson('/api/core/dashboard/trends?module=core')->assertOk()->json('data');
        $this->assertSame(['security_events', 'accounts'], array_column($data['metrics'], 'key'));
        $this->assertSame(\App\Models\User::count(), $this->metric($data, 'accounts')['total']);
        $this->assertSame(90, $this->metric($data, 'security_events')['kept_days']);
    }

    /**
     * @description The log metrics are narrowed like the log list: the rows of the system status
     *   only for the sysadmin.
     * @input An update of the module CoreSystemStatus and one of Role; account with view-core +
     *   core-logs-view, then a sysadmin.
     * @output changes sum 1 for the account, 2 for the sysadmin.
     */
    public function test_log_metrics_hide_sysadmin_only_rows(): void
    {
        $this->logRow('update', '2026-12-05 12:00:00', 'CoreSystemStatus');
        $this->logRow('update', '2026-12-05 12:00:00', 'Role');

        $this->signIn($this->userWith(['view-core', 'core-logs-view']));
        $this->assertSame(1, $this->metric($this->getJson('/api/core/dashboard/trends?module=core')->json('data'), 'changes')['current_sum']);

        $this->signIn($this->sysadmin());
        $this->assertSame(2, $this->metric($this->getJson('/api/core/dashboard/trends?module=core')->json('data'), 'changes')['current_sum']);
    }

    /**
     * @description The other metrics: different people who signed in (one person on two days is
     *   1), every log row, exports (module Export), refused actions (`…_denied`), errors, cookie
     *   consents with the share allowing analytics.
     * @input Sysadmin; two logins of account A (two days), one of B, an export, an update_denied,
     *   a log_error; consents 3 (2 with analytics); range 1m.
     * @output active_users sum 2 (buckets: 1, 2); log_entries 6; exports 1; denied 1; errors 1;
     *   cookie_consents 3 with ratio 67.
     */
    public function test_other_metrics(): void
    {
        $admin = $this->sysadmin();
        $this->signIn($admin);
        $other = $this->user();
        $this->logRow('login_success', '2026-12-05 09:00:00', 'Auth', $admin->id);
        $this->logRow('login_success', '2026-12-06 09:00:00', 'Auth', $admin->id);
        $this->logRow('login_success', '2026-12-06 10:00:00', 'Auth', $other->id);
        $this->logRow('export_csv', '2026-12-06 11:00:00', 'Export', $admin->id);
        $this->logRow('update_denied', '2026-12-06 12:00:00', 'Role', $other->id);
        $this->logRow('log_error', '2026-12-06 13:00:00', 'Application');
        foreach ([true, true, false] as $i => $analytics) {
            CookieConsent::create(['consent_id' => "1111111{$i}-1111-4111-8111-111111111111", 'version' => 1, 'functional' => true, 'analytics' => $analytics, 'marketing' => false]);
        }

        $data = $this->getJson('/api/core/dashboard/trends?module=core&range=1m', ['X-Timezone' => 'Europe/Prague'])->assertOk()->json('data');
        $active = $this->metric($data, 'active_users');
        $this->assertSame([2, 1, 2], [$active['current_sum'], $active['current'][27], $active['current'][28]]);
        $this->assertSame([6, 1, 1, 1], [$this->metric($data, 'log_entries')['current_sum'], $this->metric($data, 'exports')['current_sum'], $this->metric($data, 'denied')['current_sum'], $this->metric($data, 'errors')['current_sum']]);
        $this->assertSame([3, 67], [$this->metric($data, 'cookie_consents')['current_sum'], $this->metric($data, 'cookie_consents')['ratio']]);
    }

    /**
     * @description The filter of the log area belongs to the metrics whose rows come from several
     *   areas (changes, log entries, refused actions, errors) - not to the sign-ins (always Auth)
     *   nor the exports. Its options are the areas of the rows of the metric; a chosen one adds the
     *   narrowed series and the node keeps the whole count; a value the metric does not have means
     *   all; a filter of another form is refused.
     * @input Logins in Auth, an update in Role; no filter; filter_log_module=Role; =Nope;
     *   filter_log_module=<script>; filter_x[]=1.
     * @output logins and exports without a filter; options changes [Role], log_entries [Auth,
     *   Role], errors []; Role: log_entries sum 3 with filtered sum 1, changes filtered 1, errors
     *   value null and filtered null; Nope: no value; 422, 422.
     */
    public function test_log_area_filter(): void
    {
        $this->signIn($this->sysadmin());
        $this->logRow('login_success', '2026-12-05 09:00:00');
        $this->logRow('login_success', '2026-12-06 09:00:00');
        $this->logRow('update', '2026-12-06 10:00:00', 'Role');

        $all = $this->getJson('/api/core/dashboard/trends?module=core')->assertOk()->json('data');
        $this->assertSame([null, null], [$this->metric($all, 'logins')['filter'], $this->metric($all, 'exports')['filter']]);
        $this->assertSame(['key' => 'log_module', 'options' => ['Role'], 'value' => null], $this->metric($all, 'changes')['filter']);
        $this->assertSame(['Auth', 'Role'], $this->metric($all, 'log_entries')['filter']['options']);
        $this->assertSame([], $this->metric($all, 'errors')['filter']['options']);
        $this->assertNull($this->metric($all, 'log_entries')['filtered']);

        $role = $this->getJson('/api/core/dashboard/trends?module=core&filter_log_module=Role')->assertOk()->json('data');
        $entries = $this->metric($role, 'log_entries');
        $this->assertSame(['Role', 3, 1], [$entries['filter']['value'], $entries['current_sum'], $entries['filtered']['current_sum']]);
        $this->assertSame(1, $this->metric($role, 'changes')['filtered']['current_sum']);
        $this->assertSame([null, null], [$this->metric($role, 'errors')['filter']['value'], $this->metric($role, 'errors')['filtered']]);

        $nope = $this->getJson('/api/core/dashboard/trends?module=core&filter_log_module=Nope')->assertOk()->json('data');
        $this->assertSame([null, null], [$this->metric($nope, 'log_entries')['filter']['value'], $this->metric($nope, 'log_entries')['filtered']]);
        $this->getJson('/api/core/dashboard/trends?module=core&filter_log_module=' . urlencode('<script>'))->assertStatus(422);
        $this->getJson('/api/core/dashboard/trends?module=core&filter_x[]=1')->assertStatus(422);
    }

    /**
     * @description A missing / unknown module or period is refused; an application the user may
     *   not open answers empty lists.
     * @input No module; module nope; range 12m; module of the first application for an account
     *   without its tab permission (trends and attention).
     * @output 422, 422, 422; 200 with metrics [] and items [].
     */
    public function test_validation_and_closed_application(): void
    {
        $this->signIn($this->userWith(['view-core']));
        $this->getJson('/api/core/dashboard/trends')->assertStatus(422);
        $this->getJson('/api/core/dashboard/attention?module=nope')->assertStatus(422);
        $this->getJson('/api/core/dashboard/trends?module=core&range=12m')->assertStatus(422);

        $appId = array_key_first(AppRegistry::apps());
        $this->assertNotNull($appId);
        $this->getJson("/api/core/dashboard/trends?module={$appId}")->assertOk()->assertJsonPath('data.metrics', []);
        $this->getJson("/api/core/dashboard/attention?module={$appId}")->assertOk()->assertJsonPath('data.items', []);
    }

    /**
     * @description Both endpoints need the sign-in; each has its own limit of 60 requests a minute
     *   (a dashboard asks every minute - a full limit of one does not block the other).
     * @input No sign-in (trends, attention); then an account with view-core: 61 requests of the
     *   trends of a closed application (a quick empty answer), then the attention.
     * @output 401, 401; 60 × 200, the 61st 429; the attention still 200.
     */
    public function test_requires_sign_in_and_has_its_own_limit(): void
    {
        $this->getJson('/api/core/dashboard/trends?module=core')->assertUnauthorized();
        $this->getJson('/api/core/dashboard/attention?module=core')->assertUnauthorized();

        $this->signIn($this->userWith(['view-core']));
        $appId = array_key_first(AppRegistry::apps());
        for ($i = 0; $i < 60; $i++) {
            $this->getJson("/api/core/dashboard/trends?module={$appId}")->assertOk();
        }
        $this->getJson("/api/core/dashboard/trends?module={$appId}")->assertStatus(429);
        $this->getJson("/api/core/dashboard/attention?module={$appId}")->assertOk();
    }

    /**
     * @description Attention of the core: security events waiting for a triage, activation links
     *   expiring within 3 days (only of accounts not yet activated), failing / warning checks of
     *   the last run of the system status and applications with an error in the last hour - the
     *   last two only for the sysadmin / the applications the user may open; nothing = no item.
     * @input Sysadmin with nothing to do; then a new warning security event, links expiring in 2
     *   days (not activated + activated account) and in 5 days, a run with fail + warn + ok, an
     *   error of the first application 10 minutes ago; then an account with view-core +
     *   core-security-view.
     * @output []; security_events_new 1 danger (preset link), activations_expiring 1 warning,
     *   system_status 2 danger, apps_errors 1 danger; the account: only security_events_new.
     */
    public function test_attention_items(): void
    {
        $this->signIn($this->sysadmin());
        CoreSystemCheck::create(['status' => 'ok', 'trigger' => 'schedule', 'duration_ms' => 1, 'open_alerts' => [], 'checks' => [['key' => 'db', 'status' => 'ok']]]);
        $this->getJson('/api/core/dashboard/attention?module=core')->assertOk()->assertJsonPath('data.items', []);

        CoreSecurityEvent::create(['fingerprint' => str_repeat('b', 64), 'event_type' => 'login_failed', 'severity' => 'warning', 'ip_address' => '10.0.0.2', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $pending = $this->user(['activated_at' => null]);
        $active = $this->user();
        foreach ([[$pending, 2], [$active, 2], [$this->user(['activated_at' => null]), 5]] as [$user, $days]) {
            AccountActivationToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', Str::random(20)), 'expires_at' => now()->addDays($days)]);
        }
        CoreSystemCheck::create(['status' => 'fail', 'trigger' => 'schedule', 'duration_ms' => 1, 'open_alerts' => [],
            'checks' => [['key' => 'db', 'status' => 'fail'], ['key' => 'queue', 'status' => 'warn'], ['key' => 'disk', 'status' => 'ok']]]);
        $app = array_values(AppRegistry::apps())[0];
        $app->logModel()::query()->insert(['origin' => 'system', 'event_type' => 'error', 'module' => 'Test', 'description' => 'Failure', 'created_at' => now()->subMinutes(10)]);

        $items = collect($this->getJson('/api/core/dashboard/attention?module=core')->assertOk()->json('data.items'))->keyBy('key');
        $this->assertSame(['count' => 1, 'link' => '/admin/core/security-events?preset=new', 'severity' => 'danger', 'countable' => true], collect($items['security_events_new'])->only('count', 'link', 'severity', 'countable')->all());
        $this->assertSame([1, 'warning'], [$items['activations_expiring']['count'], $items['activations_expiring']['severity']]);
        $this->assertSame([2, 'danger'], [$items['system_status']['count'], $items['system_status']['severity']]);
        $this->assertSame([1, 'danger'], [$items['apps_errors']['count'], $items['apps_errors']['severity']]);

        $this->signIn($this->userWith(['view-core', 'core-security-view']));
        $this->assertSame(['security_events_new'], array_column($this->getJson('/api/core/dashboard/attention?module=core')->json('data.items'), 'key'));
    }

    /**
     * @description The checks of the system status that do not run need attention (sysadmin only,
     *   without a count): no run at all, or the last one older than the limit (30 min); a fresh
     *   run clears it.
     * @input Sysadmin with no run; a run 31 minutes old; a run 5 minutes old; an account with
     *   view-core + core-security-view and no fresh run.
     * @output system_status_stale (warning, countable false, link system-status) twice; then none;
     *   the account never gets it.
     */
    public function test_attention_when_the_system_status_does_not_run(): void
    {
        $this->signIn($this->sysadmin());
        $stale = fn () => collect($this->getJson('/api/core/dashboard/attention?module=core')->assertOk()->json('data.items'))->firstWhere('key', 'system_status_stale');
        $this->assertSame(['warning', false, '/admin/core/system-status'], [$stale()['severity'], $stale()['countable'], $stale()['link']]);

        $old = CoreSystemCheck::create(['status' => 'ok', 'trigger' => 'schedule', 'duration_ms' => 1, 'open_alerts' => [], 'checks' => []]);
        $old->forceFill(['created_at' => now()->subMinutes(31)])->save();
        $this->assertNotNull($stale());

        CoreSystemCheck::create(['status' => 'ok', 'trigger' => 'schedule', 'duration_ms' => 1, 'open_alerts' => [], 'checks' => []])
            ->forceFill(['created_at' => now()->subMinutes(5)])->save();
        $this->assertNull($stale());

        CoreSystemCheck::query()->delete();
        $this->signIn($this->userWith(['view-core', 'core-security-view']));
        $this->assertNull($stale());
    }

    /**
     * @description The presets of a log list: `auth` = sign-in and password events, `changes` =
     *   changes of data (the activity filters of a dashboard).
     * @input Rows login_success, logout, create, update, error; GET core/logs with preset auth,
     *   then changes.
     * @output [login_success, logout] and [create, update] (any order).
     */
    public function test_log_presets_auth_and_changes(): void
    {
        $this->signIn($this->sysadmin());
        foreach (['login_success', 'logout', 'create', 'update', 'error'] as $i => $type) {
            $this->logRow($type, "2026-12-07 0{$i}:00:00", $type === 'create' || $type === 'update' ? 'Role' : 'Auth');
        }

        $auth = collect($this->getJson('/api/core/logs?preset=auth&per_page=50')->assertOk()->json('data'))->pluck('event_type')->sort()->values()->all();
        $changes = collect($this->getJson('/api/core/logs?preset=changes&per_page=50')->assertOk()->json('data'))->pluck('event_type')->sort()->values()->all();
        $this->assertSame(['login_success', 'logout'], $auth);
        $this->assertSame(['create', 'update'], $changes);
    }
}
