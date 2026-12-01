<?php

/**
 * @file SystemStatusAccessTest.php
 * @path api/tests/Feature/Core/SystemStatusAccessTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Security of Core → Stav systému: every endpoint answers ONLY the sysadmin role -
 *   nobody signed out, no account with every permission (even keys named like the feature), no
 *   blocked account; every refusal is a security event; the Core badge of the status is the
 *   sysadmin's only; the own e-mail choice is never part of another answer and cannot be set
 *   through the accounts API; no answer, stored run or e-mail holds a secret of the configuration.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 */

namespace Tests\Feature\Core;

use App\Http\Middleware\EnsureSysadmin;
use App\Mail\Core\SystemStatusAlertMail;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Core\CoreSystemCheck;
use App\Models\User;
use App\Support\SystemStatus\CertificateProbe;
use App\Support\SystemStatus\SystemHeartbeat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SystemStatusAccessTest extends TestCase
{
    /** Every endpoint of the system status: [method, path, body]. */
    private const ENDPOINTS = [
        ['GET', '/api/core/system-status', []],
        ['GET', '/api/core/system-status/runs/1', []],
        ['GET', '/api/core/system-status/runs?hour=2026-12-01T15:00:00Z', []],
        ['POST', '/api/core/system-status/check', []],
        ['GET', '/api/core/system-status/notifications', []],
        ['PUT', '/api/core/system-status/notifications', ['email' => true]],
    ];

    /**
     * @description Permission keys of an account that has "everything" a role can grant - also keys
     *   that look like they could open the feature.
     */
    private const EVERYTHING = [
        'view-core', 'view-web', 'view-eshop', 'core-logs-view', 'core-security-view', 'core-security-update',
        'core-security-delete', 'core-administrators-view', 'core-administrators-update', 'core-legal-config-view',
        'core-legal-config-update', 'core-languages-view', 'sysadmin', 'core-system-status', 'core-system-status-view',
        'system-status', 'view-js-servers',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // never a real TLS connection from the tests
        $this->app->instance(CertificateProbe::class, new class extends CertificateProbe {
            public function expiresAt(string $host, int $port, float $timeout): ?int
            {
                return null;
            }
        });
    }

    /**
     * @description A stored run with a failed and a warning check.
     * @return CoreSystemCheck
     */
    private function failingRun(): CoreSystemCheck
    {
        return CoreSystemCheck::create([
            'status' => 'fail', 'trigger' => 'schedule', 'duration_ms' => 5, 'open_alerts' => [],
            'checks' => [
                ['key' => 'database', 'status' => 'fail', 'code' => 'unreachable', 'values' => ['driver' => 'mysql']],
                ['key' => 'disk_space', 'status' => 'warn', 'code' => 'low', 'values' => ['free_percent' => 9.5]],
                ['key' => 'version', 'status' => 'ok', 'code' => 'ok', 'values' => ['version' => 'dev']],
            ],
        ]);
    }

    /**
     * @description Switches the e-mails of the system status on for an account (the column is not
     *   mass assignable - only the own PUT of the system status sets it).
     * @param User $user Account.
     * @return User The same account, fresh.
     */
    private function optIn(User $user): User
    {
        DB::table('users')->where('id', $user->id)->update(['notify_system_status' => true]);

        return $user->fresh();
    }

    /**
     * @description Sends the request of an endpoint.
     * @param array{0: string, 1: string, 2: array<string, mixed>} $endpoint Method, path, body.
     * @return \Illuminate\Testing\TestResponse
     */
    private function request(array $endpoint): \Illuminate\Testing\TestResponse
    {
        return $this->json($endpoint[0], $endpoint[1], $endpoint[2]);
    }

    /**
     * @description Signed out: every endpoint answers 401 and nothing runs.
     * @input The 6 endpoints without a token.
     * @output 401 each; no run stored.
     */
    public function test_signed_out_is_refused(): void
    {
        foreach (self::ENDPOINTS as $endpoint) {
            $this->request($endpoint)->assertUnauthorized();
        }
        $this->assertSame(0, CoreSystemCheck::count());
    }

    /**
     * @description An account with every permission (also keys named "sysadmin", "system-status"
     *   …) is refused on every endpoint with 403 and a security event naming the sysadmin role;
     *   the refused POST runs nothing and the refused PUT changes nothing.
     * @input The 6 endpoints as an account with EVERYTHING.
     * @output 403 'Insufficient permissions.' ×6; 6 permission_denied events (warning, required
     *   sysadmin, user id); no run; notify_system_status still false.
     */
    public function test_every_permission_is_not_enough(): void
    {
        $this->failingRun();
        $admin = $this->signIn($this->userWith(self::EVERYTHING));

        foreach (self::ENDPOINTS as $endpoint) {
            $this->request($endpoint)->assertForbidden()->assertExactJson(['message' => 'Insufficient permissions.']);
        }

        $events = CoreSecurityEvent::where('event_type', 'permission_denied')->get();
        $this->assertSame(6, (int) $events->sum('occurrences'));
        foreach ($events as $event) {
            $this->assertSame('warning', $event->severity);
            $this->assertSame('sysadmin', $event->context_data['required_permission']);
            $this->assertSame($admin->id, (int) $event->user_id);
        }
        $this->assertSame(1, CoreSystemCheck::count());
        $this->assertFalse((bool) DB::table('users')->where('id', $admin->id)->value('notify_system_status'));
    }

    /**
     * @description A role that only looks like the sysadmin (other case, spaces) is not the sysadmin.
     * @input Accounts with the roles 'Sysadmin', 'SYSADMIN', ' sysadmin', 'sysadmin2'.
     * @output 403 on GET core/system-status for each.
     */
    public function test_a_lookalike_role_is_refused(): void
    {
        foreach (['Sysadmin', 'SYSADMIN', ' sysadmin', 'sysadmin2'] as $name) {
            $this->signIn($this->user([], $this->role($name, self::EVERYTHING)));
            $this->getJson('/api/core/system-status')->assertForbidden();
        }
    }

    /**
     * @description A blocked account is refused even with the sysadmin role (defence in depth -
     *   the API never lets a sysadmin be blocked).
     * @input A blocked sysadmin.
     * @output 403 and a permission_denied event.
     */
    public function test_a_blocked_sysadmin_is_refused(): void
    {
        $this->signIn($this->sysadmin(['is_blocked' => true]));

        $this->getJson('/api/core/system-status')->assertForbidden();
        $this->assertSecurityEvent('permission_denied', 'warning');
    }

    /**
     * @description The sysadmin opens every endpoint.
     * @input The 6 endpoints as a sysadmin (GET runs/{id} of a stored run).
     * @output 200, 200, 200, 201, 200, 200; no security event.
     */
    public function test_the_sysadmin_passes(): void
    {
        $run = $this->failingRun();
        $this->signIn($this->sysadmin());

        $this->getJson('/api/core/system-status')->assertOk();
        $this->getJson("/api/core/system-status/runs/{$run->id}")->assertOk();
        $this->getJson('/api/core/system-status/runs?hour=2026-12-01T15:00:00Z')->assertOk();
        $this->postJson('/api/core/system-status/check')->assertCreated();
        $this->getJson('/api/core/system-status/notifications')->assertOk();
        $this->putJson('/api/core/system-status/notifications', ['email' => true])->assertOk();
        $this->assertSame(0, CoreSecurityEvent::count());
    }

    /**
     * @description The traces of the system status in Core → Logs are the sysadmin's only: an
     *   account with core-logs-view (and every other permission) never gets the rows of the module
     *   CoreSystemStatus nor the export rows of its reports - not in the list, a filter, the
     *   search nor the detail (404); its other rows (an export of the log itself) it reads; the
     *   sysadmin reads all of them.
     * @input Sysadmin: check now, report TXT, e-mails on, export of the log; then an account with
     *   every permission lists the log (all, module filter, search), opens the hidden rows; then the
     *   sysadmin lists it.
     * @output Reader: no CoreSystemStatus row, no "api/core/system-status" text, the log export
     *   row present; filter / search empty; 404 ×3. Sysadmin: 3 hidden rows + the export of the log.
     */
    public function test_the_log_rows_are_the_sysadmins_only(): void
    {
        $sysadmin = $this->sysadmin();
        $this->signIn($sysadmin);
        $run = $this->postJson('/api/core/system-status/check')->assertCreated()->json('data');
        $this->getJson("/api/core/system-status/runs/{$run['id']}?export=txt")->assertOk();
        $this->putJson('/api/core/system-status/notifications', ['email' => true])->assertOk();
        $this->getJson('/api/core/logs?export=csv&per_page=5')->assertOk();

        $hidden = fn (array $row) => $row['module'] === 'CoreSystemStatus' || str_contains((string) $row['description'], 'api/core/system-status');
        $all = $this->getJson('/api/core/logs?no_pagination=1')->assertOk()->json('data');
        $secret = array_values(array_filter($all, $hidden));
        $this->assertCount(3, $secret);
        $this->assertNotEmpty(array_filter($all, fn (array $row) => str_contains((string) $row['description'], 'from api/core/logs')));

        $this->signIn($this->userWith(self::EVERYTHING));
        $rows = $this->getJson('/api/core/logs?no_pagination=1')->assertOk()->json('data');
        $this->assertSame([], array_values(array_filter($rows, $hidden)));
        $this->assertNotEmpty(array_filter($rows, fn (array $row) => str_contains((string) $row['description'], 'from api/core/logs')));
        $this->getJson('/api/core/logs?module=CoreSystemStatus')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/core/logs?search=system-status')->assertOk()->assertJsonCount(0, 'data');
        foreach ($secret as $row) {
            $this->getJson("/api/core/logs/{$row['id']}")->assertNotFound();
        }

        $this->signIn($sysadmin);
        $this->getJson("/api/core/logs/{$secret[0]['id']}")->assertOk();
    }

    /**
     * @description The middleware without a signed-in account (normally refused earlier by
     *   auth:sanctum): 401 and an unauthenticated attempt.
     * @input EnsureSysadmin::handle() without a user.
     * @output 401 "Not logged in."; unauthenticated_access_attempt (info, required sysadmin).
     */
    public function test_the_middleware_refuses_a_missing_user(): void
    {
        $request = Request::create('/api/core/system-status', 'GET');
        $request->setUserResolver(fn () => null);

        $response = (new EnsureSysadmin())->handle($request, fn () => response('passed'));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSecurityEvent('unauthenticated_access_attempt', 'info');
        $this->assertSame('sysadmin', CoreSecurityEvent::first()->context_data['required_permission']);
    }

    /**
     * @description The Core badge of the system status is the sysadmin's only: an account with
     *   every permission never gets the kind; the sysadmin gets it (orange, number of problems).
     * @input A failing run (1 failure, 1 warning); GET core/notifications as EVERYTHING, as sysadmin.
     * @output No core_system_status kind; kind {module core, link /admin/core/system-status, count 2, attention}.
     */
    public function test_the_badge_is_the_sysadmins_only(): void
    {
        $this->failingRun();

        $this->signIn($this->userWith(self::EVERYTHING));
        $kinds = $this->getJson('/api/core/notifications')->assertOk()->json('data.kinds');
        $this->assertNotContains('core_system_status', array_column($kinds, 'kind'));

        $this->signIn($this->sysadmin());
        $kinds = collect($this->getJson('/api/core/notifications')->assertOk()->json('data.kinds'))->keyBy('kind');
        $this->assertSame(
            ['kind' => 'core_system_status', 'module' => 'core', 'link' => '/admin/core/system-status', 'count' => 2, 'attention' => true],
            $kinds['core_system_status']
        );
    }

    /**
     * @description The page of the manual about the system status is the sysadmin's only: not in
     *   the menu, not readable and not found by the search for an account with every permission.
     * @input GET knowledge-base, pages/system-status, search 'stav systému' as EVERYTHING and as sysadmin.
     * @output not listed / 404 / no hit; listed / 200 with chapters / hits on the page.
     */
    public function test_the_manual_page_is_the_sysadmins_only(): void
    {
        $this->signIn($this->userWith(self::EVERYTHING));
        $this->assertNotContains('system-status', array_column($this->getJson('/api/knowledge-base')->assertOk()->json('data'), 'id'));
        $this->getJson('/api/knowledge-base/pages/system-status')->assertNotFound();
        $hits = $this->getJson('/api/knowledge-base/search?q=' . urlencode('fronta úloh worker') . '&lang=cz')->assertOk()->json('data');
        $this->assertNotContains('system-status', array_column($hits, 'page'));

        $this->signIn($this->sysadmin());
        $this->assertContains('system-status', array_column($this->getJson('/api/knowledge-base')->json('data'), 'id'));
        $this->getJson('/api/knowledge-base/pages/system-status')->assertOk()->assertJsonPath('data.header', 'Stav systému - kontroly instalace');
        $hits = $this->getJson('/api/knowledge-base/search?q=' . urlencode('fronta úloh worker') . '&lang=cz')->assertOk()->json('data');
        $this->assertContains('system-status', array_column($hits, 'page'));
    }

    /**
     * @description The own e-mail choice of a sysadmin is part of no other answer (own profile,
     *   the account list and detail of an administrator, the serialized model) and the accounts
     *   API cannot change it, not even for the own account.
     * @input Sysadmin with the choice on; GET own core/users/{id}; PUT own (password confirmed)
     *   with the field false;
     *   an administrator: the list; another sysadmin: the list + the detail.
     * @output No `notify_system_status` key anywhere; the choice still on.
     */
    public function test_the_choice_never_leaves_the_system_status(): void
    {
        $sysadmin = $this->optIn($this->sysadmin());
        $this->assertTrue((bool) DB::table('users')->where('id', $sysadmin->id)->value('notify_system_status'));
        $this->assertArrayNotHasKey('notify_system_status', $sysadmin->fresh()->toArray());

        $this->signIn($sysadmin);
        $own = $this->getJson("/api/core/users/{$sysadmin->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('notify_system_status', $own);
        $this->confirmPassword("user:{$sysadmin->id}");
        $this->putJson("/api/core/users/{$sysadmin->id}", ['notify_system_status' => false])->assertOk();
        $this->assertTrue((bool) DB::table('users')->where('id', $sysadmin->id)->value('notify_system_status'));

        $this->signIn($this->userWith(['core-administrators-view']));
        $this->assertStringNotContainsString('notify_system_status', $this->getJson('/api/core/users')->assertOk()->getContent());

        $this->signIn($this->sysadmin());
        $this->assertStringNotContainsString('notify_system_status', $this->getJson('/api/core/users')->assertOk()->getContent());
        $this->assertStringNotContainsString('notify_system_status', $this->getJson("/api/core/users/{$sysadmin->id}")->assertOk()->getContent());
    }

    /**
     * @description No secret of the configuration gets into an answer, a stored run or an e-mail:
     *   the application key, the passwords of the database / mail / Redis, the host of the
     *   database, the paths of the server - also when checks fail.
     * @input Distinctive secrets in the configuration; a failing heartbeat; POST check, GET index,
     *   GET the run; the problem e-mail rendered.
     * @output None of the secrets (nor the storage path) in any response, in the stored row or in
     *   the e-mail.
     */
    public function test_no_secret_leaves_the_server(): void
    {
        $secrets = [
            'app.key'                                => 'base64:' . base64_encode('APP-KEY-SECRET-0123456789abcdef'),
            'database.connections.mysql.password'    => 'DB-PASSWORD-SECRET',
            'database.connections.mysql.host'        => 'db-internal-host.secret',
            'database.redis.default.password'        => 'REDIS-PASSWORD-SECRET',
            'mail.mailers.smtp.password'             => 'MAIL-PASSWORD-SECRET',
            'mail.mailers.smtp.host'                 => 'smtp-internal.secret',
        ];
        config($secrets);
        config(['queue.default' => 'database', 'mail.default' => 'smtp', 'app.frontend_url' => 'https://www.example.com']);
        Mail::fake();
        $sysadmin = $this->signIn($this->optIn($this->sysadmin()));
        SystemHeartbeat::touch(SystemHeartbeat::SCHEDULER);

        $run = $this->postJson('/api/core/system-status/check')->assertCreated();
        $bodies = [
            $run->getContent(),
            $this->getJson('/api/core/system-status')->assertOk()->getContent(),
            $this->getJson('/api/core/system-status/runs/' . $run->json('data.id'))->assertOk()->getContent(),
            (string) DB::table('core_system_checks')->value('checks'),
        ];
        Mail::assertSent(SystemStatusAlertMail::class, function (SystemStatusAlertMail $mail) use (&$bodies, $sysadmin) {
            $bodies[] = $mail->render() . $mail->envelope()->subject;

            return $mail->hasTo($sysadmin->user_email);
        });

        $needles = [...array_values($secrets), 'APP-KEY-SECRET', storage_path(), base_path()];
        foreach ($bodies as $index => $body) {
            foreach ($needles as $needle) {
                $this->assertStringNotContainsString($needle, $body, "body {$index} leaks {$needle}");
            }
        }
    }

    /**
     * @description A user whose role is not loaded and one whose role is loaded are judged the same.
     * @input A sysadmin fetched fresh (roles not loaded) and with roles loaded.
     * @output 200 both.
     */
    public function test_the_role_is_read_whether_loaded_or_not(): void
    {
        $sysadmin = $this->sysadmin();
        $this->signIn(User::find($sysadmin->id));
        $this->getJson('/api/core/system-status')->assertOk();
        $this->signIn(User::with('roles')->find($sysadmin->id));
        $this->getJson('/api/core/system-status')->assertOk();
    }
}
