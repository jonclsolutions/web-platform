<?php

/**
 * @file SystemStatusApiTest.php
 * @path api/tests/Feature/Core/SystemStatusApiTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API of Core → Stav systému as a sysadmin: the overview (newest run, stopped checks,
 *   history by hours, last runs, settings, the own choice), one run, "Zkontrolovat teď" (stored,
 *   logged, once a minute over all accounts) and the own e-mail choice (validated, logged when
 *   changed).
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\CertificateProbe;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SystemStatusApiTest extends TestCase
{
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
     * @description Stores a run at a given time.
     * @param string $status ok | warn | fail.
     * @param \DateTimeInterface $at Time of the run.
     * @param string $trigger schedule | manual.
     * @return CoreSystemCheck
     */
    private function runAt(string $status, \DateTimeInterface $at, string $trigger = 'schedule'): CoreSystemCheck
    {
        $checks = [['key' => 'database', 'status' => 'ok', 'code' => 'ok', 'values' => ['ms' => 3]]];
        if ($status !== 'ok') {
            $checks[] = ['key' => 'disk_space', 'status' => $status, 'code' => 'low', 'values' => ['free_percent' => 9.5, 'path' => '/srv/secret']];
        }
        $run = CoreSystemCheck::create(['status' => $status, 'trigger' => $trigger, 'checks' => $checks, 'open_alerts' => [], 'duration_ms' => 7]);
        $run->created_at = $at;
        $run->save();

        return $run;
    }

    /**
     * @description Before the first run: no newest run, the checks count as stopped, empty history,
     *   the settings of the configuration, the button free, the own choice off.
     * @input GET core/system-status as a sysadmin, no run stored.
     * @output latest null, stale true, history [], recent [], settings {10, 7, 60, 30, thresholds},
     *   manual_retry_after 0, no e-mail choice (it lives in My account → Preferences).
     */
    public function test_the_overview_before_the_first_run(): void
    {
        $this->signIn($this->sysadmin());

        $this->getJson('/api/core/system-status')->assertOk()
            ->assertJsonPath('data.latest', null)
            ->assertJsonPath('data.stale', true)
            ->assertJsonPath('data.history', [])
            ->assertJsonPath('data.recent', [])
            ->assertJsonPath('data.settings.interval_minutes', 10)
            ->assertJsonPath('data.settings.retention_days', 7)
            ->assertJsonPath('data.settings.manual_cooldown_seconds', 60)
            ->assertJsonPath('data.settings.stale_after_minutes', 30)
            ->assertJsonPath('data.settings.thresholds.disk_warn_percent', 15)
            ->assertJsonPath('data.settings.thresholds.certificate_fail_days', 7)
            ->assertJsonPath('data.manual_retry_after', 0)
            ->assertJsonMissingPath('data.notify_email');
    }

    /**
     * @description With runs: the newest with its checks (unsafe values dropped), the history by
     *   hours (worst state, number of runs, the newest worst run; nothing older than 7 days), the
     *   last runs newest first with their counts, at most 20.
     * @input Runs: 8 days ago fail; 2 h ago ok + warn + ok; 1 h ago fail + ok; 25 ok runs now.
     * @output latest = the newest ok run, stale false; history: [2 h: warn, 3 runs, the warn run],
     *   [1 h: fail, 2 runs, the fail run], [now: ok, 25 runs]; recent 10, newest first, the warn
     *   run counted (failed 0, warnings 1); no `path` value.
     */
    public function test_the_overview_with_history(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(30));
        $this->runAt('fail', now()->subDays(8));
        $this->runAt('ok', now()->subHours(2)->startOfHour()->addMinutes(1));
        $warn = $this->runAt('warn', now()->subHours(2)->startOfHour()->addMinutes(11));
        $this->runAt('ok', now()->subHours(2)->startOfHour()->addMinutes(21));
        $fail = $this->runAt('fail', now()->subHour()->startOfHour()->addMinutes(1));
        $this->runAt('ok', now()->subHour()->startOfHour()->addMinutes(11));
        for ($i = 0; $i < 25; $i++) {
            $newest = $this->runAt('ok', now());
        }
        $this->signIn($this->sysadmin());

        $data = $this->getJson('/api/core/system-status')->assertOk()->json('data');

        $this->assertSame($newest->id, $data['latest']['id']);
        $this->assertSame('ok', $data['latest']['status']);
        $this->assertSame([['key' => 'database', 'status' => 'ok', 'code' => 'ok', 'values' => ['ms' => 3]]], $data['latest']['checks']);
        $this->assertFalse($data['stale']);

        $this->assertSame([
            ['hour' => now()->subHours(2)->startOfHour()->utc()->toIso8601ZuluString(), 'status' => 'warn', 'runs' => 3, 'run_id' => $warn->id],
            ['hour' => now()->subHour()->startOfHour()->utc()->toIso8601ZuluString(), 'status' => 'fail', 'runs' => 2, 'run_id' => $fail->id],
            ['hour' => now()->startOfHour()->utc()->toIso8601ZuluString(), 'status' => 'ok', 'runs' => 25, 'run_id' => $newest->id],
        ], $data['history']);

        $this->assertCount(10, $data['recent']);
        $this->assertSame($newest->id, $data['recent'][0]['id']);
        $this->assertSame(['id', 'status', 'trigger', 'created_at', 'duration_ms', 'failed', 'warnings'], array_keys($data['recent'][0]));

        $warnRun = $this->getJson("/api/core/system-status/runs/{$warn->id}")->assertOk()->json('data');
        $this->assertSame(['failed' => 0, 'warnings' => 1], ['failed' => $warnRun['failed'], 'warnings' => $warnRun['warnings']]);
        $this->assertSame(['free_percent' => 9.5], $warnRun['checks'][1]['values']);
    }

    /**
     * @description The checks count as stopped when the newest run is older than 30 minutes.
     * @input The newest run 31 minutes old.
     * @output stale true.
     */
    public function test_an_old_run_means_the_checks_stopped(): void
    {
        $this->runAt('ok', now()->subMinutes(31));
        $this->signIn($this->sysadmin());

        $this->getJson('/api/core/system-status')->assertOk()->assertJsonPath('data.stale', true);
    }

    /**
     * @description One run by its id; anything else than a stored id is a 404.
     * @input GET runs/{id}; runs/999; runs/abc; runs/ with 19 digits.
     * @output 200 with its checks; 404 ×3.
     */
    public function test_one_run(): void
    {
        $run = $this->runAt('warn', now());
        $this->signIn($this->sysadmin());

        $this->getJson("/api/core/system-status/runs/{$run->id}")->assertOk()
            ->assertJsonPath('data.id', $run->id)
            ->assertJsonPath('data.status', 'warn')
            ->assertJsonPath('data.checks.1.key', 'disk_space');
        $this->getJson('/api/core/system-status/runs/999')->assertNotFound();
        $this->getJson('/api/core/system-status/runs/abc')->assertNotFound();
        $this->getJson('/api/core/system-status/runs/' . str_repeat('9', 19))->assertNotFound();
    }

    /**
     * @description The runs of one hour (a cell of the grid): every run of that hour oldest first,
     *   with their counts, nothing of the next hour - the hour of the grid is UTC as the database
     *   keeps it (issue #86); runs at a Prague clock must come back in their cell (winter +01:00
     *   and summer +02:00 alike); the hour may be written with an
     *   offset or milliseconds (as the browser sends it); anything else than a whole hour is a 422.
     * @input Runs at 14:59, 15:00, 15:10 (warn), 15:59 (manual), 16:00 Prague time on 1 December;
     *   the hour of the 15:10 run in the history (14:00Z); the same as 15:00+01:00 and
     *   14:00:00.000Z; 15:00Z; a run at 15:10 Prague on 1 July and its history hour; an empty hour;
     *   'abc', 15:30, month 13, 30 February, hour 25, empty, none.
     * @output 3 runs [15:00, 15:10, 15:59] with trigger / counts; the same twice; 15:00Z = the
     *   16:00 run only; July: 13:00Z = that run; []; 422 HOUR_INVALID ×7.
     */
    public function test_the_runs_of_an_hour(): void
    {
        $this->assertSame(['UTC', 'Europe/Prague'], [config('app.timezone'), config('app.display_timezone')]);
        $prague = fn (int $hour, int $minute) => now()->setTimezone('Europe/Prague')->setTime($hour, $minute)->utc();
        $this->travelTo('2026-12-01T18:00:00Z');
        $this->runAt('ok', $prague(14, 59));
        $first = $this->runAt('ok', $prague(15, 0));
        $warn = $this->runAt('warn', $prague(15, 10));
        $manual = $this->runAt('ok', $prague(15, 59), 'manual');
        $late = $this->runAt('fail', $prague(16, 0));
        $this->signIn($this->sysadmin());

        $cell = collect($this->getJson('/api/core/system-status')->assertOk()->json('data.history'))->firstWhere('run_id', $warn->id);
        $this->assertSame('2026-12-01T14:00:00Z', $cell['hour']);

        $runs = $this->getJson('/api/core/system-status/runs?hour=' . $cell['hour'])->assertOk()->json('data');
        $this->assertSame([$first->id, $warn->id, $manual->id], array_column($runs, 'id'));
        $this->assertSame(['ok', 'warn', 'ok'], array_column($runs, 'status'));
        $this->assertSame([0, 1, 0], array_column($runs, 'warnings'));
        $this->assertSame('manual', $runs[2]['trigger']);
        $this->assertArrayNotHasKey('checks', $runs[0]);

        foreach (['2026-12-01T15:00:00+01:00', '2026-12-01T14:00:00.000Z'] as $same) {
            $this->getJson('/api/core/system-status/runs?hour=' . urlencode($same))->assertOk()->assertJsonCount(3, 'data');
        }
        $this->assertSame([$late->id], array_column($this->getJson('/api/core/system-status/runs?hour=2026-12-01T15:00:00Z')->json('data'), 'id'));
        $this->getJson('/api/core/system-status/runs?hour=2026-12-01T03:00:00Z')->assertOk()->assertExactJson(['data' => []]);

        $this->travelTo('2026-07-01T18:00:00Z');
        $summer = $this->runAt('ok', $prague(15, 10));
        $cell = collect($this->getJson('/api/core/system-status')->json('data.history'))->firstWhere('run_id', $summer->id);
        $this->assertSame('2026-07-01T13:00:00Z', $cell['hour']);
        $this->assertSame([$summer->id], array_column($this->getJson('/api/core/system-status/runs?hour=' . $cell['hour'])->json('data'), 'id'));

        foreach (['abc', '2026-12-01T15:30:00Z', '2026-13-01T15:00:00Z', '2026-02-30T15:00:00Z', '2026-12-01T25:00:00Z', ''] as $bad) {
            $this->getJson('/api/core/system-status/runs?hour=' . urlencode($bad))->assertStatus(422)->assertJsonPath('error_code', 'HOUR_INVALID');
        }
        $this->getJson('/api/core/system-status/runs')->assertStatus(422);
    }

    /**
     * @description Downloading the report loads the run with `?export=` - the server writes the
     *   download to the core log as one record; an unknown format is not logged.
     * @input GET runs/{id}?export=txt; ?export=json; ?export=pdf.
     * @output 200 ×3; core log export_txt and export_json 'Exported 1 records … runs/{id}'; no export_pdf.
     */
    public function test_a_report_download_is_logged(): void
    {
        $run = $this->runAt('ok', now());
        $this->signIn($this->sysadmin());

        $this->getJson("/api/core/system-status/runs/{$run->id}?export=txt")->assertOk();
        $this->getJson("/api/core/system-status/runs/{$run->id}?export=json")->assertOk();
        $this->getJson("/api/core/system-status/runs/{$run->id}?export=pdf")->assertOk();

        $this->assertCoreLog('export_txt', "Exported 1 records (TXT) from api/core/system-status/runs/{$run->id}");
        $this->assertCoreLog('export_json', "Exported 1 records (JSON) from api/core/system-status/runs/{$run->id}");
        $this->assertSame(2, CoreLog::where('module', 'Export')->count());
    }

    /**
     * @description "Zkontrolovat teď" runs every configured check, stores a manual run and writes
     *   the core log; a second click within a minute - also by another sysadmin - is refused with
     *   the seconds to wait; after the minute it runs again.
     * @input POST check; POST again (another sysadmin); GET overview; 61 s later POST.
     * @output 201 trigger manual with the 18 checks in the configured order + core log row; 429
     *   CHECK_TOO_SOON, retry_after 1-60 and the Retry-After header; manual_retry_after > 0; 201.
     */
    public function test_check_now(): void
    {
        $this->signIn($this->sysadmin());

        $run = $this->postJson('/api/core/system-status/check')->assertCreated()->json('data');
        $this->assertSame('manual', $run['trigger']);
        $this->assertSame(
            ['database', 'migrations', 'cache', 'queue_worker', 'failed_jobs', 'realtime', 'scheduler', 'disk_space', 'storage', 'backups', 'containers', 'system_updates', 'host_status', 'certificate', 'environment', 'mail', 'version', 'report'],
            array_column($run['checks'], 'key')
        );
        $this->assertCoreLog('system_check_run', 'System checks run by hand');
        $this->assertSame('CoreSystemStatus', CoreLog::where('event_type', 'system_check_run')->value('module'));

        $this->signIn($this->sysadmin());
        $refused = $this->postJson('/api/core/system-status/check')->assertStatus(429)->assertJsonPath('error_code', 'CHECK_TOO_SOON');
        $this->assertGreaterThanOrEqual(1, $refused->json('retry_after'));
        $this->assertLessThanOrEqual(60, $refused->json('retry_after'));
        $this->assertSame((string) $refused->json('retry_after'), $refused->headers->get('Retry-After'));
        $this->assertSame(1, CoreSystemCheck::count());
        $this->assertGreaterThan(0, $this->getJson('/api/core/system-status')->json('data.manual_retry_after'));

        $this->travel(61)->seconds();
        $this->postJson('/api/core/system-status/check')->assertCreated();
        $this->assertSame(2, CoreSystemCheck::count());
    }

    /**
     * @description A scheduled run does not block the button.
     * @input A scheduled run now; POST check.
     * @output 201.
     */
    public function test_a_scheduled_run_does_not_block_the_button(): void
    {
        $this->runAt('ok', now());
        $this->signIn($this->sysadmin());

        $this->postJson('/api/core/system-status/check')->assertCreated();
    }

    /**
     * @description The own e-mail choice: read, switched on / off for the signed-in account only,
     *   validated, logged only when it changes.
     * @input GET; PUT true; PUT true again; GET; PUT 'yes please'; PUT {}; PUT false.
     * @output false; true + log row; true, no second row; true; 422 ×2; false + second log row.
     */
    public function test_the_own_email_choice(): void
    {
        $me = $this->signIn($this->sysadmin());
        $other = $this->sysadmin();

        $this->getJson('/api/core/system-status/notifications')->assertOk()->assertExactJson(['data' => ['email' => false]]);
        $this->putJson('/api/core/system-status/notifications', ['email' => true])->assertOk()->assertExactJson(['data' => ['email' => true]]);
        $this->assertTrue((bool) DB::table('users')->where('id', $me->id)->value('notify_system_status'));
        $this->assertFalse((bool) DB::table('users')->where('id', $other->id)->value('notify_system_status'));
        $this->assertCoreLog('system_status_notifications_updated', 'switched on');

        $this->putJson('/api/core/system-status/notifications', ['email' => true])->assertOk();
        $this->assertSame(1, CoreLog::where('event_type', 'system_status_notifications_updated')->count());
        $this->getJson('/api/core/system-status/notifications')->assertOk()->assertJsonPath('data.email', true);

        $this->putJson('/api/core/system-status/notifications', ['email' => 'yes please'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->putJson('/api/core/system-status/notifications', [])->assertStatus(422)->assertJsonValidationErrors('email');

        $this->putJson('/api/core/system-status/notifications', ['email' => false])->assertOk()->assertJsonPath('data.email', false);
        $this->assertCoreLog('system_status_notifications_updated', 'switched off');
        $this->assertSame(2, CoreLog::where('event_type', 'system_status_notifications_updated')->count());
    }
}
