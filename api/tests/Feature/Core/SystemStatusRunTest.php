<?php

/**
 * @file SystemStatusRunTest.php
 * @path api/tests/Feature/Core/SystemStatusRunTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The run of the system checks and what follows it: the stored run (worst state, a
 *   crashing check isolated and logged to the server log only, 7 days of history), the e-mails
 *   (one per problem and one when fixed, only failures, only to the sysadmins who switched them on
 *   and may get e-mails, a cooldown against a check that keeps switching, delivered also when the
 *   cache or the mail server fails), the texts and the content of the e-mail, the Artisan command,
 *   the scheduler entries, the heartbeat of the queue worker and the Core badge.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 */

namespace Tests\Feature\Core;

use App\Mail\Core\SystemStatusAlertMail;
use App\Models\Core\CoreSecuritySetting;
use App\Models\Core\CoreSystemCheck;
use App\Models\User;
use App\Services\Notifications\CoreNotificationSource;
use App\Services\Notifications\NotificationContext;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;
use App\Support\SystemStatus\SystemHeartbeat;
use App\Support\SystemStatus\SystemStatus;
use App\Support\SystemStatus\SystemStatusAlerts;
use App\Support\SystemStatus\SystemStatusTexts;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * @description A check whose next result the test sets (key `fake`).
 */
final class FakeSystemCheck implements SystemCheck
{
    /** @var CheckResult|null Result of the next runs (null = ok). */
    public static ?CheckResult $result = null;

    public function key(): string
    {
        return 'fake';
    }

    public function run(): CheckResult
    {
        return self::$result ?? CheckResult::ok();
    }
}

/**
 * @description A second check that warns (key `fake_warning`).
 */
final class WarningSystemCheck implements SystemCheck
{
    public function key(): string
    {
        return 'fake_warning';
    }

    public function run(): CheckResult
    {
        return CheckResult::warn('low', ['free_percent' => 9.5]);
    }
}

/**
 * @description A check that throws with a secret in its message (key `crashing`).
 */
final class CrashingSystemCheck implements SystemCheck
{
    public function key(): string
    {
        return 'crashing';
    }

    public function run(): CheckResult
    {
        throw new \RuntimeException('mysql://root:SECRET-PASSWORD@db');
    }
}

class SystemStatusRunTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeSystemCheck::$result = null;
        config(['system_status.checks' => [FakeSystemCheck::class]]);
        Mail::fake();
    }

    /**
     * @description Switches the e-mails of the system status on for an account.
     * @param User $user Account.
     * @return User The same account, fresh.
     */
    private function optIn(User $user): User
    {
        DB::table('users')->where('id', $user->id)->update(['notify_system_status' => true]);

        return $user->fresh();
    }

    /**
     * @description Runs the checks with the given result of the fake check.
     * @param CheckResult|null $result Result (null = ok).
     * @return CoreSystemCheck
     */
    private function runWith(?CheckResult $result): CoreSystemCheck
    {
        FakeSystemCheck::$result = $result;

        return app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_SCHEDULE);
    }

    /**
     * @description E-mails sent so far, as [kind, recipient, keys].
     * @return array<int, array{0: string, 1: string, 2: array<int, string>}>
     */
    private function sentMails(): array
    {
        return Mail::sent(SystemStatusAlertMail::class)
            ->map(fn (SystemStatusAlertMail $mail) => [$mail->kind, $mail->to[0]['address'], $mail->keys])
            ->values()->all();
    }

    // ── the run ─────────────────────────────────────────────────────────────────

    /**
     * @description A run stores the worst state, the trigger, its time and every result; a check
     *   that throws becomes `fail` / `crashed` without its message, the other checks still run and
     *   the server log (never Core → Logs) gets the class of the error; a configured class that is
     *   not a check is skipped.
     * @input Checks: fake (ok), crashing, warning, stdClass; Log spied.
     * @output status fail, trigger schedule, 3 results in order (crashing: fail / crashed, no
     *   values); log stack without `database` warned once with the class only; no secret stored.
     */
    public function test_a_run_isolates_a_crashing_check(): void
    {
        config(['system_status.checks' => [FakeSystemCheck::class, CrashingSystemCheck::class, WarningSystemCheck::class, \stdClass::class]]);
        Log::shouldReceive('stack')->once()->with(['single'])->andReturnSelf();
        Log::shouldReceive('warning')->once()->with("System check 'crashing' crashed (RuntimeException).");

        $run = app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_SCHEDULE);

        $this->assertSame('fail', $run->status);
        $this->assertSame('schedule', $run->trigger);
        $this->assertGreaterThanOrEqual(0, $run->duration_ms);
        $this->assertSame([
            ['key' => 'fake', 'status' => 'ok', 'code' => 'ok', 'values' => []],
            ['key' => 'crashing', 'status' => 'fail', 'code' => 'crashed', 'values' => []],
            ['key' => 'fake_warning', 'status' => 'warn', 'code' => 'low', 'values' => ['free_percent' => 9.5]],
        ], $run->fresh()->checks);
        $this->assertStringNotContainsString('SECRET', (string) DB::table('core_system_checks')->value('checks'));
        $this->assertSame(['crashing'], $run->keysWith('fail'));
        $this->assertSame(2, $run->problemCount());
    }

    /**
     * @description The server log of the system status uses the channels of the stack without
     *   `database`; with only `database` in the stack it falls back to `single`.
     * @input Stack [daily, database]; stack [database].
     * @output Log::stack([daily]); Log::stack([single]).
     */
    public function test_the_log_never_goes_to_the_core_log(): void
    {
        config(['logging.channels.stack.channels' => ['daily', 'database']]);
        Log::shouldReceive('stack')->once()->with(['daily'])->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('one');
        SystemStatus::log('one');

        config(['logging.channels.stack.channels' => ['database']]);
        Log::shouldReceive('stack')->once()->with(['single'])->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('two');
        SystemStatus::log('two');
    }

    /**
     * @description The boundary of the retention: a run older than 7 days by a minute goes, a run
     *   younger by a minute stays - deleted by the next run itself, every time.
     * @input Runs 7 days + 1 min and 7 days - 1 min old; a run; then 2 minutes later another run.
     * @output After the first run: 2 left (the younger one and the new one); after the second the
     *   formerly younger one is older than 7 days and gone too: the 2 new runs left.
     */
    public function test_every_run_prunes_at_the_boundary(): void
    {
        $old = CoreSystemCheck::create(['status' => 'ok', 'trigger' => 'schedule', 'checks' => [], 'duration_ms' => 1]);
        $old->created_at = now()->subDays(7)->subMinute();
        $old->save();
        $young = CoreSystemCheck::create(['status' => 'ok', 'trigger' => 'schedule', 'checks' => [], 'duration_ms' => 1]);
        $young->created_at = now()->subDays(7)->addMinute();
        $young->save();

        $first = $this->runWith(null);
        $this->assertSame([$young->id, $first->id], CoreSystemCheck::orderBy('id')->pluck('id')->all());

        $this->travel(2)->minutes();
        $second = $this->runWith(null);
        $this->assertSame([$first->id, $second->id], CoreSystemCheck::orderBy('id')->pluck('id')->all());
    }

    /**
     * @description Runs older than the retention are deleted by every run.
     * @input Runs 8 days and 6 days old; a run now.
     * @output The 8 days old one is gone, 2 runs left; prune() alone deletes nothing more.
     */
    public function test_old_runs_are_pruned(): void
    {
        foreach ([8, 6] as $days) {
            $old = CoreSystemCheck::create(['status' => 'ok', 'trigger' => 'schedule', 'checks' => [], 'duration_ms' => 1]);
            $old->created_at = now()->subDays($days);
            $old->save();
        }

        $this->runWith(null);

        $this->assertSame(2, CoreSystemCheck::count());
        $this->assertSame(0, SystemStatus::prune());
    }

    // ── e-mails ─────────────────────────────────────────────────────────────────

    /**
     * @description Only sysadmins who switched the e-mails on, are active, not blocked and allowed
     *   by the e-mail policy get them - never another account with the choice on.
     * @input Sysadmins: on (a), off, on + blocked, on + not activated, on + other domain; an
     *   account with every permission and the choice on; primary domain company.cz.
     * @output recipients() = [a].
     */
    public function test_only_opted_in_sysadmins_receive(): void
    {
        CoreSecuritySetting::current()->update(['primary_email_domain' => 'company.cz']);
        $a = $this->optIn($this->sysadmin(['user_email' => 'a@company.cz']));
        $this->sysadmin(['user_email' => 'off@company.cz']);
        $this->optIn($this->sysadmin(['user_email' => 'blocked@company.cz', 'is_blocked' => true]));
        $this->optIn($this->sysadmin(['user_email' => 'pending@company.cz', 'activated_at' => null]));
        $this->optIn($this->sysadmin(['user_email' => 'out@elsewhere.cz']));
        $this->optIn($this->userWith(['view-core', 'core-security-view', 'sysadmin'], ['user_email' => 'admin@company.cz']));

        $this->assertSame([$a->id], SystemStatusAlerts::recipients()->pluck('id')->all());
    }

    /**
     * @description One e-mail per problem: a new failure is e-mailed and stays open, the same
     *   failure again sends nothing, its fix is e-mailed and closes it, a warning is never
     *   e-mailed; a check that keeps switching gets no second problem e-mail within the cooldown
     *   (and so no resolved e-mail either), after it again.
     * @input Runs: fail, fail, ok, warn, fail (cooldown), ok, 61 min later fail.
     * @output Mails: problem [fake]; -; resolved [fake]; -; -; -; problem [fake]; open_alerts follow.
     */
    public function test_one_email_per_problem(): void
    {
        $me = $this->optIn($this->sysadmin());

        $this->assertSame(['fake'], $this->runWith(CheckResult::fail('down'))->open_alerts);
        $this->assertSame([['problem', $me->user_email, ['fake']]], $this->sentMails());

        $this->assertSame(['fake'], $this->runWith(CheckResult::fail('down'))->open_alerts);
        $this->assertCount(1, $this->sentMails());

        $this->assertSame([], $this->runWith(null)->open_alerts);
        $this->assertSame(['resolved', $me->user_email, ['fake']], $this->sentMails()[1]);

        $this->runWith(CheckResult::warn('slow'));
        $this->assertSame([], $this->runWith(CheckResult::fail('down'))->open_alerts);
        $this->runWith(null);
        $this->assertCount(2, $this->sentMails());

        $this->travel(61)->minutes();
        $this->assertSame(['fake'], $this->runWith(CheckResult::fail('down'))->open_alerts);
        $this->assertSame(['problem', $me->user_email, ['fake']], $this->sentMails()[2]);
    }

    /**
     * @description Nobody switched the e-mails on: nothing is sent, the problem is still tracked.
     * @input A sysadmin with the choice off; a failing run.
     * @output No e-mail; open_alerts [fake].
     */
    public function test_no_recipient_no_email(): void
    {
        $this->sysadmin();

        $this->assertSame(['fake'], $this->runWith(CheckResult::fail('down'))->open_alerts);
        Mail::assertNothingSent();
    }

    /**
     * @description When the cache itself is down the problem e-mail still goes out.
     * @input Cache::add throws; a failing run.
     * @output A problem e-mail.
     */
    public function test_a_cache_outage_does_not_silence_the_email(): void
    {
        $me = $this->optIn($this->sysadmin());
        Cache::shouldReceive('add')->andThrow(new \RuntimeException('redis down'));

        $this->runWith(CheckResult::fail('down'));

        $this->assertSame([['problem', $me->user_email, ['fake']]], $this->sentMails());
    }

    /**
     * @description A failing delivery or unreadable recipients never break the run - each is
     *   written to the server log with the class of the error only.
     * @input Mail::to throws on the problem e-mail; the roles table is gone for the resolved one.
     * @output Both runs stored; two log warnings.
     */
    public function test_delivery_problems_do_not_break_the_run(): void
    {
        $this->optIn($this->sysadmin());
        Log::shouldReceive('stack')->twice()->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('System status e-mail was not sent (RuntimeException).');
        Log::shouldReceive('warning')->once()->with('System status e-mail: the recipients cannot be read (Illuminate\Database\QueryException).');
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp password wrong'));

        $this->runWith(CheckResult::fail('down'));
        Schema::drop('user_roles');
        $this->runWith(null);

        $this->assertSame(2, CoreSystemCheck::count());
    }

    /**
     * @description The problem e-mail: subject with the installation (company name and host) and
     *   the number of new problems, the new failures, the other failures, the warnings, a link to
     *   the page, how to stop the e-mails; the resolved e-mail lists what works again and what
     *   still fails. Only names and sentences - no values outside the texts.
     * @input A run with fake (new), database (already failing), a warning; problem and resolved
     *   e-mails rendered.
     * @output Subjects '[… - www.example.com] System status: 1 new problem' / 'resolved'; the
     *   texts in the right blocks; the link /admin/core/system-status.
     */
    public function test_the_email_content(): void
    {
        config(['app.frontend_url' => 'https://www.example.com']);
        $run = CoreSystemCheck::create(['status' => 'fail', 'trigger' => 'schedule', 'duration_ms' => 1, 'checks' => [
            ['key' => 'fake', 'status' => 'fail', 'code' => 'down', 'values' => []],
            ['key' => 'database', 'status' => 'fail', 'code' => 'unreachable', 'values' => ['driver' => 'mysql']],
            ['key' => 'disk_space', 'status' => 'warn', 'code' => 'low', 'values' => ['free_percent' => 9.5, 'free_gb' => 4.2]],
        ]]);

        $problem = new SystemStatusAlertMail(SystemStatusAlertMail::PROBLEM, $run, ['fake']);
        $this->assertMatchesRegularExpression('/^\[.+ - www\.example\.com\] System status: 1 new problem$/', $problem->envelope()->subject);
        $html = $problem->render();
        $this->assertStringContainsString('started to fail', $html);
        $this->assertStringContainsString('New problems', $html);
        $this->assertStringContainsString('Fake</strong> - Result: down.', $html);
        $this->assertStringContainsString('Other failures', $html);
        $this->assertStringContainsString('The database cannot be reached.', $html);
        $this->assertStringContainsString('Warnings', $html);
        $this->assertStringContainsString('Only 9.5 % free (4.2 GB).', $html);
        $this->assertStringContainsString('https://www.example.com/admin/core/system-status', $html);
        $this->assertStringContainsString('My account → Preferences', $html);

        $two = new SystemStatusAlertMail(SystemStatusAlertMail::PROBLEM, $run, ['fake', 'database']);
        $this->assertStringEndsWith('System status: 2 new problems', $two->envelope()->subject);

        $resolved = new SystemStatusAlertMail(SystemStatusAlertMail::RESOLVED, $run, ['cache']);
        $this->assertStringEndsWith('] System status: resolved', $resolved->envelope()->subject);
        $html = $resolved->render();
        $this->assertStringContainsString('works again', $html);
        $this->assertStringContainsString('Cache</strong> - Not part of the checks any more.', $html);
        $this->assertStringContainsString('Still failing', $html);
        $this->assertStringNotContainsString('Warnings', $html);

        config(['app.frontend_url' => '', 'app.url' => '']);
        $this->assertStringNotContainsString(' - ', SystemStatusAlertMail::installation());
    }

    /**
     * @description The texts of the e-mail: known names and sentences with their values, a generic
     *   sentence for a crash, fallbacks for an unknown key or code, booleans as yes / no, a value
     *   missing in the result shown as '?'.
     * @input label(database), label(some_new_check); describe of known, crashed, unknown, bool,
     *   missing values.
     * @output 'Database', 'Some new check', the sentences.
     */
    public function test_the_texts_of_the_email(): void
    {
        $this->assertSame('Database', SystemStatusTexts::label('database'));
        $this->assertSame('Some new check', SystemStatusTexts::label('some_new_check'));
        $this->assertSame('Responds slowly: 250 ms.', SystemStatusTexts::describe(['key' => 'database', 'code' => 'slow', 'values' => ['ms' => 250]]));
        $this->assertSame('The check crashed - see the server log.', SystemStatusTexts::describe(['key' => 'cache', 'code' => 'crashed']));
        $this->assertSame('Result: odd.', SystemStatusTexts::describe(['key' => 'cache', 'code' => 'odd']));
        $this->assertSame('Environment "local" (not production).', SystemStatusTexts::describe(['key' => 'environment', 'code' => 'not_production', 'values' => ['env' => 'local', 'debug' => true]]));
        $this->assertSame('Result: x.', SystemStatusTexts::describe(['key' => 'x', 'code' => 'x', 'values' => ['flag' => false]]));
        $this->assertSame('Round trip in ? ms (redis).', SystemStatusTexts::describe(['key' => 'cache', 'code' => 'ok', 'values' => ['store' => 'redis']]));
        $this->assertSame('Only 9 % free (? GB).', SystemStatusTexts::describe(['key' => 'disk_space', 'code' => 'low', 'values' => ['free_percent' => 9, 'ok' => true]]));
        foreach (array_keys(SystemStatusTexts::RESULTS) as $key) {
            $this->assertMatchesRegularExpression('/^(\*|[a-z_]+)\.[a-z_]+$/', $key);
        }
    }

    // ── command, scheduler, heartbeat ───────────────────────────────────────────

    /**
     * @description `php artisan system:check` stores a scheduled run, prints one line per check and
     *   the overall state, and exits 1 on a failure, 0 otherwise.
     * @input Fake check ok; then failing.
     * @output Exit 0 with 'OK    fake' and 'Overall: ok'; exit 1 with 'FAIL  fake  down'; 2 runs.
     */
    public function test_the_command(): void
    {
        $this->artisan('system:check')->expectsOutputToContain('OK    fake')->expectsOutputToContain('Overall: ok')->assertExitCode(0);
        FakeSystemCheck::$result = CheckResult::fail('down');
        $this->artisan('system:check')->expectsOutputToContain('FAIL  fake           down')->assertExitCode(1);

        $this->assertSame(['schedule', 'schedule'], CoreSystemCheck::pluck('trigger')->all());
    }

    /**
     * @description The scheduler runs the checks every 10 minutes and writes its own beat every
     *   minute; the beat entry really writes the beat.
     * @input The schedule of routes/console.php; the heartbeat callback run.
     * @output system:check '*\/10 * * * *' in the background; 'system-status-heartbeat' every
     *   minute; a scheduler beat stored.
     */
    public function test_the_schedule(): void
    {
        $events = collect(app(Schedule::class)->events());

        $check = $events->first(fn ($event) => str_contains((string) $event->command, 'system:check'));
        $this->assertNotNull($check);
        $this->assertSame('*/10 * * * *', $check->expression);
        $this->assertTrue($check->runInBackground);

        $beat = $events->first(fn ($event) => $event instanceof CallbackEvent && $event->description === 'system-status-heartbeat');
        $this->assertNotNull($beat);
        $this->assertSame('* * * * *', $beat->expression);
        $beat->run($this->app);
        $this->assertSame(0, SystemHeartbeat::ageMinutes(SystemHeartbeat::SCHEDULER));
    }

    /**
     * @description The queue worker writes its beat whenever it asks for a job - the event of
     *   `queue:work` and of every `queue:work --once` run by `queue:listen` alike; the daemon loop
     *   event alone (not fired by `queue:listen`) writes nothing.
     * @input Event Looping; then JobPopping.
     * @output No beat after Looping; a queue beat after JobPopping.
     */
    public function test_the_worker_writes_the_queue_beat_when_it_asks_for_a_job(): void
    {
        SystemHeartbeat::resetThrottle();
        event(new Looping('database', 'default'));
        $this->assertNull(SystemHeartbeat::ageMinutes(SystemHeartbeat::QUEUE));

        event(new JobPopping('database', 'default'));
        $this->assertSame(0, SystemHeartbeat::ageMinutes(SystemHeartbeat::QUEUE));
    }

    /**
     * @description A real `queue:work --once` (what `queue:listen` runs) on an empty database queue
     *   reports the worker - the case the local environment uses.
     * @input Database queue with an empty jobs table; artisan queue:work --once.
     * @output A queue beat stored; the system check queue_worker ok.
     */
    public function test_a_single_worker_run_reports_the_worker(): void
    {
        Schema::create('jobs', function ($table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        config(['queue.default' => 'database', 'queue.connections.database.connection' => null]);
        SystemHeartbeat::resetThrottle();

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertExitCode(0);

        $this->assertSame(0, SystemHeartbeat::ageMinutes(SystemHeartbeat::QUEUE));
        $this->assertSame('ok', (new \App\Support\SystemStatus\Checks\QueueWorkerCheck())->run()->status);
    }

    // ── Core badge ──────────────────────────────────────────────────────────────

    /**
     * @description The Core badge of the system status: no run = 0; the problems of the newest run
     *   (failures + warnings); a newest run older than 30 minutes = at least 1 (the checks
     *   stopped), or its problems when more.
     * @input No run; a run with 1 failure + 1 warning; it 31 min old; an ok run 31 min old.
     * @output 0; 2; 2; 1.
     */
    public function test_the_badge_count(): void
    {
        $count = function (): int {
            $context = new NotificationContext('core', 'view-core', null, [], now());
            $kinds = collect((new CoreNotificationSource())->kinds($context))->keyBy('kind');

            return $kinds['core_system_status']['count'];
        };
        $this->assertSame(0, $count());

        config(['system_status.checks' => [FakeSystemCheck::class, WarningSystemCheck::class]]);
        $run = $this->runWith(CheckResult::fail('down'));
        $this->assertSame(2, $count());
        $run->created_at = now()->subMinutes(31);
        $run->save();
        $this->assertSame(2, $count());

        $run->checks = [['key' => 'fake', 'status' => 'ok', 'code' => 'ok', 'values' => []]];
        $run->save();
        $this->assertSame(1, $count());
    }

    /**
     * @description The migration creates both tables and the column (and does nothing when they
     *   exist), down() removes them again.
     * @input The tables / column of the test schema dropped; up(); up() again; down().
     * @output Tables and column exist; no error; tables and column gone.
     */
    public function test_the_migration(): void
    {
        Schema::drop('core_system_checks');
        Schema::drop('core_system_heartbeats');
        Schema::table('users', fn ($table) => $table->dropColumn('notify_system_status'));
        $migration = require base_path('database/migrations/2026_12_01_000001_create_core_system_status.php');

        $migration->up();
        $this->assertTrue(Schema::hasTable('core_system_checks'));
        $this->assertTrue(Schema::hasTable('core_system_heartbeats'));
        $this->assertTrue(Schema::hasColumns('core_system_checks', ['status', 'trigger', 'checks', 'open_alerts', 'duration_ms', 'created_at']));
        $this->assertTrue(Schema::hasColumn('users', 'notify_system_status'));
        $migration->up();

        $migration->down();
        $this->assertFalse(Schema::hasTable('core_system_checks'));
        $this->assertFalse(Schema::hasTable('core_system_heartbeats'));
        $this->assertFalse(Schema::hasColumn('users', 'notify_system_status'));
        $migration->down();
    }

    /**
     * @description NotificationContext tells the sysadmin (no permission list) from the others.
     * @input Context with null permissions; with every permission.
     * @output true; false.
     */
    public function test_the_context_knows_the_sysadmin(): void
    {
        $this->assertTrue((new NotificationContext('core', 'view-core', null, [], now()))->isSysadmin());
        $this->assertFalse((new NotificationContext('core', 'view-core', ['view-core', 'sysadmin'], [], now()))->isSysadmin());
    }
}
