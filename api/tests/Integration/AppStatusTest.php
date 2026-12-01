<?php

/**
 * @file AppStatusTest.php
 * @path api/tests/Integration/AppStatusTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Integration tests of the status overview of the applications
 *   (CoreAppStatusController, AppManifest::availability() of the web, the e-shop and the project
 *   portal): which applications the user gets, online / maintenance, the diagnosis from the audit
 *   logs (activity, errors in the last hour / 24 hours) and the health derived from it, the
 *   errors preset of the log lists and the indexes of the logs.
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts); the settings / log models of the three applications.
 */

namespace Tests\Integration;

use App\Apps\JsCreator\Models\JsCreatorLog;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectPortalSetting;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Web\Models\WebLog;
use App\Apps\Web\Models\WebSiteSetting;
use App\Support\Database\AuditLogSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * @description GET /api/core/apps/status.
 */
class AppStatusTest extends TestCase
{
    /**
     * @description Writes a row of an audit log.
     * @param class-string $model Log model.
     * @param string $eventType Event type.
     * @param string|null $at Time of the row (default now).
     * @return void
     */
    private function logRow(string $model, string $eventType, ?string $at = null): void
    {
        $model::query()->insert([
            'created_at' => $at ?? now(), 'origin' => 'admin', 'event_type' => $eventType, 'module' => 'Test',
            'description' => 'test', 'user_plain' => 'test',
        ]);
    }

    /**
     * @description The endpoint needs a signed-in user; a user gets only the applications of his
     *   tab permissions, the sysadmin all of them in the registry order.
     * @input Guest; user with view-web; sysadmin.
     * @output 401; ['web']; every switched-on application of the registry in its order.
     */
    public function test_applications_of_the_user(): void
    {
        $this->getJson('/api/core/apps/status')->assertStatus(401);

        $this->signIn($this->userWith(['view-web']));
        $this->assertSame(['web'], array_column($this->getJson('/api/core/apps/status')->assertOk()->json('data'), 'id'));

        $this->signIn($this->sysadmin());
        $this->assertSame(array_keys(\App\Support\Apps\AppRegistry::apps()), array_column($this->getJson('/api/core/apps/status')->json('data'), 'id'));
    }

    /**
     * @description Health: online without errors = ok (no settings row = online); maintenance =
     *   offline with its text; an error in the last hour = warning; an error of earlier today only
     *   counts in errors_24h (a fixed problem does not stay amber), one 3 days old only shows as
     *   the last error; the diagnosis counts the log rows of the last 24 hours and reports no
     *   response time (it measured the log reads, not the application).
     * @input Web: 2 rows now (1 error); e-shop off with a text; portal: 1 row, an error 5 hours
     *   ago and one 3 days ago.
     * @output web warning, activity 2, errors_1h 1, errors_24h 1; shop offline, active false, its
     *   text; portal ok, activity 2, errors_1h 0, errors_24h 1, last_error_at set; no response_ms.
     */
    public function test_health_and_diagnostics(): void
    {
        $this->signIn($this->sysadmin());
        WebSiteSetting::create(['is_web_active' => true]);
        ShopSiteSetting::create(['is_shop_active' => false, 'maintenance_message' => 'Inventory today']);
        $this->logRow(WebLog::class, 'create');
        $this->logRow(WebLog::class, 'error');
        $this->logRow(ProjectPortalLog::class, 'update');
        $this->logRow(ProjectPortalLog::class, 'error', now()->subHours(5)->toDateTimeString());
        $this->logRow(ProjectPortalLog::class, 'error', now()->subDays(3)->toDateTimeString());

        $apps = collect($this->getJson('/api/core/apps/status')->assertOk()->json('data'))->keyBy('id');

        $web = $apps['web'];
        $this->assertSame(['warning', true, 2, 1, 1], [$web['health'], $web['active'], $web['diagnostics']['activity_24h'], $web['diagnostics']['errors_1h'], $web['diagnostics']['errors_24h']]);
        $this->assertArrayNotHasKey('response_ms', $web['diagnostics']);
        $this->assertSame(['offline', false, 'Inventory today'], [$apps['shop']['health'], $apps['shop']['active'], $apps['shop']['maintenance_message']]);
        $portal = $apps['project-portal'];
        $this->assertSame(['ok', true, 2, 0, 1], [$portal['health'], $portal['active'], $portal['diagnostics']['activity_24h'], $portal['diagnostics']['errors_1h'], $portal['diagnostics']['errors_24h']]);
        $this->assertNotNull($portal['diagnostics']['last_error_at']);
        $this->assertNotNull($portal['diagnostics']['last_activity_at']);
    }

    /**
     * @description An application without a public part (no switch) reports active null; its
     *   health still follows its errors.
     * @input js-creator: an error now.
     * @output js-creator active null, health warning, errors_1h 1.
     */
    public function test_application_without_public_part(): void
    {
        $this->signIn($this->sysadmin());
        $this->logRow(JsCreatorLog::class, 'error');

        $creator = collect($this->getJson('/api/core/apps/status')->json('data'))->firstWhere('id', 'js-creator');
        $this->assertSame([null, 'warning', 1], [$creator['active'], $creator['health'], $creator['diagnostics']['errors_1h']]);
    }

    /**
     * @description The link "errors" of the page Applications: the log of an application with
     *   `preset=errors` lists only the errors; another preset value changes nothing.
     * @input web log: create, error, update; GET web/logs?preset=errors; ?preset=nonsense.
     * @output 1 row (error); 3 rows.
     */
    public function test_log_preset_errors(): void
    {
        $this->signIn($this->sysadmin());
        $this->logRow(WebLog::class, 'create');
        $this->logRow(WebLog::class, 'error');
        $this->logRow(WebLog::class, 'update');

        $rows = $this->getJson('/api/web/logs?preset=errors')->assertOk()->json('data');
        $this->assertSame(['error'], array_column($rows, 'event_type'));
        $this->assertCount(3, $this->getJson('/api/web/logs?preset=nonsense')->assertOk()->json('data'));
    }

    /**
     * @description Every audit log has the indexes of the date and of the event type with the
     *   date (AuditLogSchema); the migration adds them to an existing log without them, skips a
     *   log that has them and removes them again on down().
     * @input web_logs of the test schema; then the indexes dropped and the migration run up/down.
     * @output indexes present; after drop + up present again; up twice no error; after down gone.
     */
    public function test_audit_logs_are_indexed(): void
    {
        $date = AuditLogSchema::dateIndex('web_logs');
        $event = AuditLogSchema::eventIndex('web_logs');
        $this->assertTrue(Schema::hasIndex('web_logs', $date) && Schema::hasIndex('web_logs', $event));

        Schema::table('web_logs', function (Blueprint $t) use ($date, $event) {
            $t->dropIndex($date);
            $t->dropIndex($event);
        });
        $migration = require base_path('database/migrations/2026_11_30_000002_index_audit_logs.php');
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('web_logs', $date) && Schema::hasIndex('web_logs', $event));
        $this->assertTrue(Schema::hasIndex('core_logs', AuditLogSchema::dateIndex('core_logs')));

        $migration->down();
        $this->assertFalse(Schema::hasIndex('web_logs', $date) || Schema::hasIndex('web_logs', $event));
    }

    /**
     * @description The switch of the portal is read fresh from its settings row.
     * @input Portal settings off with a text.
     * @output project-portal offline, active false, the text.
     */
    public function test_portal_maintenance_is_reported(): void
    {
        $this->signIn($this->sysadmin());
        ProjectPortalSetting::current()->update(['is_portal_active' => false, 'portal_maintenance_message' => 'Moving servers']);

        $portal = collect($this->getJson('/api/core/apps/status')->json('data'))->firstWhere('id', 'project-portal');
        $this->assertSame(['offline', false, 'Moving servers'], [$portal['health'], $portal['active'], $portal['maintenance_message']]);
    }
}
