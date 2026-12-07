<?php

/**
 * @file AuditLogAuditTest.php
 * @path api/tests/Feature/Core/AuditLogAuditTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the audit of the system logs (30. 11. 2026, LG-01 - LG-07): the protected
 *   retention of the audit logs (own permission, password, impact, at least a year, never off), a
 *   manual purge confirmed by the password, the application log without personal data and in the
 *   log of its application, errors counted with the crashes, the limits of the list (pages,
 *   escaped text filters, days), an export by pages logged once, and an account deleted for good
 *   kept in the logs only by its id.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers, confirmPassword()).
 */

namespace Tests\Feature\Core;

use App\Http\Controllers\Api\AuditLogController;
use App\Logging\DatabaseLogHandler;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreRetentionSetting;
use App\Models\Core\CoreSecurityEvent;
use App\Models\User;
use App\Services\Retention\RetentionPurgeService;
use App\Support\Audit\AuditLogPseudonymizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * @description Audit LG-01 - LG-07 of the system logs.
 */
class AuditLogAuditTest extends TestCase
{
    /** @description Permissions of an editor of the retention. */
    private const RETENTION_EDITOR = ['core-legal-config-view', 'core-legal-config-update'];

    /**
     * @description A row of the core log.
     * @param array<string, mixed> $attributes Overrides.
     * @return CoreLog
     */
    private function log(array $attributes = []): CoreLog
    {
        return CoreLog::create(array_merge([
            'origin' => '10.0.0.1', 'event_type' => 'update', 'module' => 'User', 'description' => 'Something happened',
            'user_id_plain' => '0', 'user_plain' => 'system',
        ], $attributes));
    }

    /**
     * @description Rows of the core log created the given number of days ago.
     * @param int $days Age in days.
     * @param int $count Number of rows.
     * @return void
     */
    private function oldLogs(int $days, int $count = 1): void
    {
        for ($i = 0; $i < $count; $i++) {
            $row = $this->log(['description' => "old {$days}"]);
            DB::table('core_logs')->where('id', $row->id)->update(['created_at' => now()->subDays($days)]);
        }
    }

    /**
     * @description Saves the period of the audit logs.
     * @param int|null $days Period.
     * @return \Illuminate\Testing\TestResponse
     */
    private function saveAuditRetention(?int $days)
    {
        return $this->putJson('/api/core/retention_settings', ['settings' => [['data_key' => RetentionPurgeService::AUDIT_LOGS, 'retention_days' => $days]]]);
    }

    /**
     * @description LG-01: a shorter period of the audit logs needs the permission core-logs-delete
     *   and the password; without the permission it is refused and logged; a longer one needs
     *   neither; the impact says how many rows a period would delete.
     * @input period 730; rows 500 and 100 days old; editor without core-logs-delete: PUT 400; with
     *   it: PUT 400 without / after the password; PUT 900; GET impact ?retention_days=400 / none.
     * @output 403 RETENTION_NEEDS_LOG_DELETE + row retention_denied, period 730; 403
     *   PASSWORD_CONFIRMATION_REQUIRED; 200 period 400; 200 period 900 at once; impact 1 row for 400
     *   days, 0 for the stored 900; nothing deleted by the saving itself.
     */
    public function test_a_shorter_log_retention_needs_its_permission_and_the_password(): void
    {
        $this->oldLogs(500);
        $this->oldLogs(100);
        $this->signIn($this->userWith(self::RETENTION_EDITOR));
        $this->getJson('/api/core/retention_settings')->assertOk();

        $this->saveAuditRetention(400)->assertForbidden()->assertJsonPath('error_code', 'RETENTION_NEEDS_LOG_DELETE');
        $this->assertSame(1, CoreLog::where('event_type', 'retention_denied')->count());
        $this->assertSame(730, CoreRetentionSetting::where('data_key', 'audit_logs')->value('retention_days'));

        $this->signIn($this->userWith([...self::RETENTION_EDITOR, 'core-logs-delete']));
        $this->getJson('/api/core/retention_settings/impact?retention_days=400')->assertOk()
            ->assertJsonPath('data.deleted_count', 1)->assertJsonPath('data.retention_days', 400);
        $this->saveAuditRetention(400)->assertForbidden()->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED');
        $this->confirmPassword('audit-retention');
        $this->saveAuditRetention(400)->assertOk();
        $this->assertSame(400, CoreRetentionSetting::where('data_key', 'audit_logs')->value('retention_days'));

        $this->signIn($this->userWith(self::RETENTION_EDITOR));
        $this->saveAuditRetention(900)->assertOk();
        $this->getJson('/api/core/retention_settings/impact')->assertOk()->assertJsonPath('data.deleted_count', 0);
        $this->assertSame(1, CoreLog::where('description', 'old 500')->count());
    }

    /**
     * @description LG-05: the audit logs are kept at least a year and never without a period; the
     *   migration raises a shorter stored period and fills a switched off one without deleting more.
     * @input sysadmin: PUT audit_logs 364 / null; stored 100 and null + the migration up().
     * @output 422 ×2; after the migration 365, then MAX_DAYS.
     */
    public function test_the_audit_logs_are_kept_at_least_a_year(): void
    {
        $this->signIn($this->sysadmin());
        $this->getJson('/api/core/retention_settings')->assertOk();
        $this->saveAuditRetention(CoreRetentionSetting::AUDIT_LOGS_MIN_DAYS - 1)->assertStatus(422);
        $this->saveAuditRetention(null)->assertStatus(422);

        $migration = require base_path('database/migrations/2026_11_30_000008_audit_log_retention_minimum.php');
        CoreRetentionSetting::where('data_key', 'audit_logs')->update(['retention_days' => 100]);
        $migration->up();
        $this->assertSame(365, CoreRetentionSetting::where('data_key', 'audit_logs')->value('retention_days'));
        CoreRetentionSetting::where('data_key', 'audit_logs')->update(['retention_days' => null]);
        $migration->up();
        $this->assertSame(CoreRetentionSetting::MAX_DAYS, CoreRetentionSetting::where('data_key', 'audit_logs')->value('retention_days'));
    }

    /**
     * @description LG-01: the manual purge deletes at once - it needs the password.
     * @input editor: POST purge; then after confirmPassword('retention-purge').
     * @output 403 PASSWORD_CONFIRMATION_REQUIRED; 200.
     */
    public function test_the_manual_purge_needs_the_password(): void
    {
        $this->signIn($this->userWith(self::RETENTION_EDITOR));
        $this->postJson('/api/core/retention_settings/purge')->assertForbidden()->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED');
        $this->confirmPassword('retention-purge');
        $this->postJson('/api/core/retention_settings/purge')->assertOk();
    }

    /**
     * @description LG-02: the application log keeps no personal data - the SQL of a database
     *   error and every e-mail address are masked in the description, the exception and the context.
     * @input error 'Mail to eva@firma.cz failed' with context {to: eva@firma.cz} and an exception
     *   whose message quotes an SQL with values and a duplicate entry.
     * @output no 'eva@firma.cz' anywhere in the row; '[masked]' and '(SQL omitted)' instead.
     */
    public function test_the_application_log_masks_personal_data(): void
    {
        Log::channel('database')->error('Mail to eva@firma.cz failed', [
            'to' => 'eva@firma.cz',
            'exception' => new RuntimeException("SQLSTATE[23000]: Duplicate entry 'eva@firma.cz' for key 'users_user_email_unique' (Connection: mysql, SQL: insert into users (user_email) values (eva@firma.cz))"),
        ]);

        $row = DB::table('core_logs')->where('event_type', 'log_error')->sole();
        $this->assertStringNotContainsString('eva@firma.cz', $row->description . $row->context_data);
        $this->assertSame('Mail to [masked] failed', $row->description);
        $this->assertStringContainsString('(SQL omitted)', json_decode($row->context_data, true)['exception']['message']);
        $this->assertSame('[masked]', json_decode($row->context_data, true)['context']['to']);
    }

    /**
     * @description LG-07: a crash of a request of an application is written to the log of that
     *   application, and its status counts it as an error; "errors only" lists the crashes too.
     *   Runs with any installed application with its own log (the core never needs a given one).
     * @input default channel database; the first installed application with a log of its own;
     *   route api/<id>/test-boom throwing; GET it; its status; a core row log_critical + error +
     *   update; GET core/logs?preset=errors.
     * @output one row log_error in the log of the application, none in core_logs; its status
     *   errors_24h 1; preset errors lists log_critical and error, not update.
     */
    public function test_crashes_of_an_application_go_to_its_log_and_count_as_errors(): void
    {
        $app = collect(\App\Support\Apps\AppRegistry::apps())->first(fn ($app) => $app->logModel() !== CoreLog::class);
        if ($app === null) {
            $this->markTestSkipped('No installed application with a log of its own.');
        }
        $logModel = $app->logModel();
        config(['logging.default' => 'database']);
        app('log')->forgetChannel();
        Route::get("api/{$app->id()}/test-boom", fn () => throw new RuntimeException('kaput'));
        $this->signIn($this->userWith(['core-logs-view']));

        $this->getJson("/api/{$app->id()}/test-boom")->assertStatus(500);
        $this->assertSame(['log_error'], $logModel::pluck('event_type')->all());
        $this->assertSame(0, CoreLog::where('event_type', 'log_error')->count());

        $critical = $this->log(['event_type' => 'log_critical']);
        $error = $this->log(['event_type' => 'error']);
        $this->log(['event_type' => 'update']);
        $this->assertEqualsCanonicalizing([$critical->id, $error->id], array_column($this->getJson('/api/core/logs?preset=errors')->json('data'), 'id'));

        $controller = new \App\Http\Controllers\Api\Core\CoreAppStatusController();
        $status = (fn () => $this->status($app))->call($controller);
        $this->assertSame(1, $status['diagnostics']['errors_24h']);
    }

    /**
     * @description LG-06: at most 100 rows a page (5000 for a page of an export); `%` and `_` typed
     *   into a text filter are plain characters; days filter the time of the event.
     * @input per_page 100000 (also with export); user_plain filter 'a_b' and '%'; rows of today and
     *   of 3 days ago, date_from / date_to = today; no_pagination over the limit.
     * @output meta.per_page 100 / 5000; 'a_b@x.cz' only (not 'axb@x.cz'); nothing for '%';
     *   today's rows only; no_pagination cut with meta.limited.
     */
    public function test_the_limits_of_the_list(): void
    {
        $this->signIn($this->userWith(['core-logs-view']));
        $underscore = $this->log(['user_plain' => 'a_b@x.cz']);
        $this->log(['user_plain' => 'axb@x.cz']);
        $old = $this->log(['user_plain' => 'old@x.cz']);
        DB::table('core_logs')->where('id', $old->id)->update(['created_at' => now()->subDays(3)]);

        $this->getJson('/api/core/logs?per_page=100000')->assertJsonPath('meta.per_page', AuditLogController::PER_PAGE_MAX);
        $this->getJson('/api/core/logs?per_page=100000&export=csv')->assertJsonPath('meta.per_page', AuditLogController::EXPORT_PAGE_MAX);
        $this->assertSame([$underscore->id], array_column($this->getJson('/api/core/logs?user_plain=a_b')->json('data'), 'id'));
        $this->assertSame([], $this->getJson('/api/core/logs?user_plain=' . urlencode('%'))->json('data'));
        $this->assertSame([$underscore->id], array_column($this->getJson('/api/core/logs?search=a_b')->json('data'), 'id'));

        $today = now()->setTimezone(config('app.display_timezone'))->toDateString();
        $ids = array_column($this->getJson("/api/core/logs?date_from={$today}&date_to={$today}")->json('data'), 'id');
        $this->assertNotContains($old->id, $ids);
        $this->assertContains($underscore->id, $ids);
        $this->assertSame([$old->id], array_column($this->getJson('/api/core/logs?date_to=' . now()->subDays(2)->setTimezone(config('app.display_timezone'))->toDateString())->json('data'), 'id'));

        $limit = new \ReflectionClassConstant(AuditLogController::class, 'EXPORT_LIMIT');
        $this->assertSame(50000, $limit->getValue());
    }

    /**
     * @description LG-03: an export loaded by pages is one log row - for its first page, with the
     *   size of the whole export (at most the limit the admin asked for), module Export.
     * @input 3 rows; GET ?export=xlsx&per_page=2&page=1, page=2; then page=1 with export_limit=2.
     * @output 2 export rows (the page 2 not logged): "Exported 3 records …", then "Exported 2 …",
     *   module Export.
     */
    public function test_an_export_by_pages_is_logged_once(): void
    {
        $this->signIn($this->userWith(['core-logs-view']));
        $this->log();
        $this->log();
        $this->log();

        $this->getJson('/api/core/logs?export=xlsx&per_page=2&page=1')->assertOk();
        $this->getJson('/api/core/logs?export=xlsx&per_page=2&page=2')->assertOk();
        $this->getJson('/api/core/logs?export=xlsx&per_page=2&page=1&export_limit=2')->assertOk();

        $rows = CoreLog::where('event_type', 'export_xlsx')->orderBy('id')->get();
        $this->assertSame(['Exported 3 records (XLSX) from api/core/logs', 'Exported 2 records (XLSX) from api/core/logs'], $rows->pluck('description')->all());
        $this->assertSame(['Export', 'Export'], $rows->pluck('module')->all());
    }

    /**
     * @description LG-04: an account deleted for good stays in the logs only by its id - as the
     *   author, in the descriptions and in the details of the logs and of the security events; a
     *   moved to the trash account keeps its e-mail; emptying the trash does the same.
     * @input account eva (#id) authoring a row; a row of another author naming her e-mail in the
     *   description and the details; a security event with her e-mail; soft delete, then delete for
     *   good; second account emptied from the trash.
     * @output after the soft delete still the e-mail; after the delete for good "deleted account
     *   #id" in user_plain, description, details and the security event, no e-mail left; the same
     *   for the account of the emptied trash.
     */
    public function test_an_account_deleted_for_good_stays_in_the_logs_only_by_its_id(): void
    {
        $admin = $this->signIn($this->sysadmin());
        $eva = $this->user(['user_email' => 'eva@firma.cz']);
        $label = AuditLogPseudonymizer::label($eva->id);
        $authored = $this->log(['user_id' => $eva->id, 'user_id_plain' => (string) $eva->id, 'user_plain' => 'eva@firma.cz', 'description' => 'User logged in: eva@firma.cz']);
        $target = $this->log(['user_plain' => $admin->user_email, 'description' => 'Updated user eva@firma.cz', 'context_data' => ['user_email' => 'eva@firma.cz']]);
        $event = CoreSecurityEvent::create(['fingerprint' => str_repeat('a', 64), 'event_type' => 'login_failed', 'severity' => 'warning', 'ip_address' => '10.0.0.1', 'context_data' => ['email' => 'eva@firma.cz'], 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $this->deleteJson("/api/core/users/{$eva->id}")->assertNoContent();
        $this->assertSame('eva@firma.cz', $authored->fresh()->user_plain);

        $this->deleteJson("/api/core/users/{$eva->id}", ['force_delete' => true])->assertNoContent();
        $this->assertSame([$label, "User logged in: {$label}"], [$authored->fresh()->user_plain, $authored->fresh()->description]);
        $this->assertSame("Updated user {$label}", $target->fresh()->description);
        $this->assertSame($label, $target->fresh()->context_data['user_email']);
        $this->assertSame($label, $event->fresh()->context_data['email']);
        $this->assertSame(0, DB::table('core_logs')->where('description', 'like', '%eva@firma.cz%')->orWhere('context_data', 'like', '%eva@firma.cz%')->orWhere('user_plain', 'eva@firma.cz')->count());

        $jan = $this->user(['user_email' => 'jan@firma.cz']);
        $this->log(['description' => 'Updated user jan@firma.cz']);
        $jan->delete();
        $this->deleteJson('/api/core/users/force-delete-all')->assertSuccessful();
        $this->assertSame(0, DB::table('core_logs')->where('description', 'like', '%jan@firma.cz%')->count());
        $this->assertSame(1, DB::table('core_logs')->where('description', 'Updated user ' . AuditLogPseudonymizer::label($jan->id))->count());
    }
}
