<?php

/**
 * @file AppSwitchTest.php
 * @path api/tests/Integration/AppSwitchTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Applications switched on / off per installation (config/apps.php `enabled`) and
 *   applications for the sysadmin role only (AppManifest::sysadminOnly()): the registry, the one
 *   rule AppManifest::openTo(), and every core feature that offers an application - the
 *   application status, the notifications, the calendar, the release notes and the session of the
 *   admin (`apps`).
 * @dependencies
 * - Tests\TestCase; test manifests and sources at the end of the file.
 */

namespace Tests\Integration;

use App\Apps\Web\WebApp;
use App\Models\Core\CoreLog;
use App\Services\Agenda\AgendaContext;
use App\Services\Agenda\AgendaSource;
use App\Services\Notifications\NotificationContext;
use App\Services\Notifications\NotificationSource;
use App\Support\Apps\AppManifest;
use App\Support\Apps\AppRegistry;
use App\Support\Changelog\Changelog;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * @description Switched-off and sysadmin-only applications.
 */
class AppSwitchTest extends TestCase
{
    /** @description Permission keys of an account with "everything" - also keys named like the role or the tab. */
    private const EVERYTHING = ['view-core', 'view-web', 'view-admin-only', 'view-switched', 'sysadmin', 'admin-only-view'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['apps.apps' => [WebApp::class, SwitchedApp::class, AdminOnlyApp::class], 'apps.enabled' => []]);
    }

    /**
     * @description The switch of an application: not listed = on; a listed value is read as a
     *   boolean (the .env gives strings).
     * @input Not listed; true, 'true', '1'; false, 'false', '0', '', null.
     * @output true; true ×3; false ×5.
     */
    public function test_the_switch_reads_like_the_env(): void
    {
        $this->assertTrue(AppRegistry::enabled('switched'));
        foreach ([true, 'true', '1'] as $on) {
            config(['apps.enabled' => ['switched' => $on]]);
            $this->assertTrue(AppRegistry::enabled('switched'), var_export($on, true));
        }
        foreach ([false, 'false', '0', '', null] as $off) {
            config(['apps.enabled' => ['switched' => $off]]);
            $this->assertFalse(AppRegistry::enabled('switched'), var_export($off, true));
        }
    }

    /**
     * @description A switched-off application does not exist for the installation: apps(), its
     *   notification and calendar sources, app() leave it out; installed(), the morph aliases and
     *   the areas of the changelog keep it (its tables and the one changelog do not depend on the
     *   switch).
     * @input switched off.
     * @output apps [web, admin-only]; installed [web, switched, admin-only]; app('switched') null;
     *   no source of it; morph alias 'switched_thing' kept; changelog area 'switched' valid.
     */
    public function test_a_switched_off_application_does_not_exist(): void
    {
        config(['apps.enabled' => ['switched' => false]]);

        $this->assertSame(['web', 'admin-only'], array_keys(AppRegistry::apps()));
        $this->assertSame(['web', 'switched', 'admin-only'], array_keys(AppRegistry::installed()));
        $this->assertNull(AppRegistry::app('switched'));
        $this->assertNotContains('switched', array_map(fn ($pair) => $pair[0]->id(), AppRegistry::notificationSources()));
        $this->assertNotContains('switched', array_map(fn ($pair) => $pair[0]->id(), AppRegistry::agendaSources()));
        $this->assertSame(CoreLog::class, AppRegistry::morphMap()['switched_thing']);
        $this->assertSame('switched', AppRegistry::ownerOfMorph('switched_thing')?->id());
        $this->assertContains('switched', app(Changelog::class)->areas());
    }

    /**
     * @description The one rule who may see an application: the sysadmin always; a sysadmin-only
     *   application nobody else, whatever the permissions; another application with its tab
     *   permission.
     * @input openTo(null), openTo(EVERYTHING), openTo([]) of both test applications.
     * @output admin-only: true, false, false; switched: true, true, false.
     */
    public function test_who_may_see_an_application(): void
    {
        $adminOnly = new AdminOnlyApp();
        $switched = new SwitchedApp();

        $this->assertSame([true, false, false], [$adminOnly->openTo(null), $adminOnly->openTo(self::EVERYTHING), $adminOnly->openTo([])]);
        $this->assertSame([true, true, false], [$switched->openTo(null), $switched->openTo(self::EVERYTHING), $switched->openTo([])]);
        $this->assertFalse((new WebApp())->sysadminOnly());
    }

    /**
     * @description The session of the admin lists the applications switched on in the
     *   installation (the admin offers no tab of another one).
     * @input switched off; GET /api/user as the sysadmin and as an account with everything.
     * @output apps [web, admin-only] for both (who may see one is decided by its own rules).
     */
    public function test_the_session_lists_the_switched_on_applications(): void
    {
        config(['apps.enabled' => ['switched' => false]]);

        $this->signIn($this->sysadmin());
        $this->getJson('/api/user')->assertOk()->assertJsonPath('data.apps', ['web', 'admin-only']);
        $this->signIn($this->userWith(self::EVERYTHING));
        $this->getJson('/api/user')->assertOk()->assertJsonPath('data.apps', ['web', 'admin-only']);
    }

    /**
     * @description The application status (page Applications): a sysadmin-only application only
     *   for the sysadmin, a switched-off one for nobody.
     * @input switched off; GET core/apps/status as an account with everything, as the sysadmin.
     * @output [web]; [web, admin-only].
     */
    public function test_the_application_status(): void
    {
        config(['apps.enabled' => ['switched' => false]]);

        $this->signIn($this->userWith(self::EVERYTHING));
        $this->assertSame(['web'], array_column($this->getJson('/api/core/apps/status')->assertOk()->json('data'), 'id'));
        $this->signIn($this->sysadmin());
        $this->assertSame(['web', 'admin-only'], array_column($this->getJson('/api/core/apps/status')->assertOk()->json('data'), 'id'));
    }

    /**
     * @description The notifications: the source of a sysadmin-only application is not even asked
     *   for another account (its numbers never leak, whatever the source checks itself); the
     *   sysadmin gets them.
     * @input An account with everything; the sysadmin.
     * @output No kind admin_only_problems, source not asked; then the kind with count 3.
     */
    public function test_the_notifications(): void
    {
        AdminOnlyNotifications::$asked = 0;
        $this->signIn($this->userWith(self::EVERYTHING));
        $kinds = $this->getJson('/api/core/notifications')->assertOk()->json('data.kinds');
        $this->assertNotContains('admin_only_problems', array_column($kinds, 'kind'));
        $this->assertSame(0, AdminOnlyNotifications::$asked);

        $this->signIn($this->sysadmin());
        $kinds = collect($this->getJson('/api/core/notifications')->assertOk()->json('data.kinds'))->keyBy('kind');
        $this->assertSame(3, $kinds['admin_only_problems']['count']);
        $this->assertSame(1, AdminOnlyNotifications::$asked);
    }

    /**
     * @description The calendar: the module of a sysadmin-only application only for the sysadmin.
     * @input An account with everything; the sysadmin; GET core/agenda of a week.
     * @output modules without admin-only, no event of it; with admin-only and its event.
     */
    public function test_the_calendar(): void
    {
        $range = '?from=' . now()->toDateString() . '&to=' . now()->addDays(7)->toDateString();
        $this->signIn($this->userWith(self::EVERYTHING));
        $data = $this->getJson('/api/core/agenda' . $range)->assertOk()->json('data');
        $this->assertNotContains('admin-only', $data['modules']);
        $this->assertNotContains('admin_only_check', array_column($data['events'], 'type'));

        $this->signIn($this->sysadmin());
        $data = $this->getJson('/api/core/agenda' . $range)->assertOk()->json('data');
        $this->assertContains('admin-only', $data['modules']);
        $this->assertContains('admin_only_check', array_column($data['events'], 'type'));
    }

    /**
     * @description The release notes: the changes of a sysadmin-only application only for the
     *   sysadmin.
     * @input v1 with a change of web and one of admin-only; an account with everything; the sysadmin.
     * @output [web]; [web, admin-only].
     */
    public function test_the_release_notes(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'changelog');
        file_put_contents($file, json_encode(['unreleased' => [], 'releases' => [['version' => 'v1', 'date' => '2026-01-01', 'changes' => [
            ['type' => 'added', 'area' => 'web', 'part' => 'admin', 'text' => 'web'],
            ['type' => 'added', 'area' => 'admin-only', 'part' => 'admin', 'text' => 'admin only'],
        ]]]]));
        $this->app->instance(Changelog::class, new Changelog($file));
        config(['app.version' => 'v1']);

        $this->signIn($this->userWith(self::EVERYTHING));
        $this->assertSame(['web'], array_column($this->getJson('/api/core/releases')->json('data.releases.0.changes'), 'area'));
        $this->signIn($this->sysadmin());
        $this->assertSame(['web', 'admin-only'], array_column($this->getJson('/api/core/releases')->json('data.releases.0.changes'), 'area'));
        @unlink($file);
    }
}

/**
 * @description An application switched on / off by the test (`switched`).
 */
final class SwitchedApp extends AppManifest
{
    public function id(): string
    {
        return 'switched';
    }

    public function tabPermission(): string
    {
        return 'view-switched';
    }

    public function logModel(): string
    {
        return CoreLog::class;
    }

    public function morphMap(): array
    {
        return ['switched_thing' => CoreLog::class];
    }

    public function notificationSources(): array
    {
        return [AdminOnlyNotifications::class];
    }

    public function agendaSources(): array
    {
        return [AdminOnlyAgenda::class];
    }
}

/**
 * @description An application for the sysadmin role only (`admin-only`).
 */
final class AdminOnlyApp extends AppManifest
{
    public function id(): string
    {
        return 'admin-only';
    }

    public function tabPermission(): string
    {
        return 'view-admin-only';
    }

    public function logModel(): string
    {
        return CoreLog::class;
    }

    public function sysadminOnly(): bool
    {
        return true;
    }

    public function notificationSources(): array
    {
        return [AdminOnlyNotifications::class];
    }

    public function agendaSources(): array
    {
        return [AdminOnlyAgenda::class];
    }
}

/**
 * @description Notifications of the test applications: kind `<module>_problems` with 3 - it does
 *   not check the sysadmin itself (the core must not ask it for another account).
 */
final class AdminOnlyNotifications implements NotificationSource
{
    /** @var int How often the source of `admin-only` was asked. */
    public static int $asked = 0;

    public function kinds(NotificationContext $context): array
    {
        if ($context->module() !== 'admin-only') {
            return [];
        }
        self::$asked++;

        return [$context->attention('admin_only_problems', '/admin/admin-only', 3)];
    }
}

/**
 * @description Calendar of the test applications: one event of `admin-only` today.
 */
final class AdminOnlyAgenda implements AgendaSource
{
    public function permissions(): array
    {
        return ['admin-only-view'];
    }

    public function events(AgendaContext $agenda, Carbon $from, Carbon $to): array
    {
        return $agenda->module() === 'admin-only'
            ? [$agenda->event('admin_only_check', 'c1', now(), 'Check', '/admin/admin-only')]
            : [];
    }

    public function reminders(AgendaContext $agenda): array
    {
        return [];
    }
}
