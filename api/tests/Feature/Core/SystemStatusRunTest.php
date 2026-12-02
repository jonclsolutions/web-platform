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
 *   cache fails, an undelivered e-mail sent again until delivered, a mail server outage, accounts
 *   switching the e-mails during a problem), the texts and the content of the e-mail, the Artisan
 *   command, the scheduler entries, the heartbeat of the queue worker, the backup of a stopped
 *   scheduler by the worker and the Core badge.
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
use App\Support\SystemStatus\Checks\MailCheck;
use App\Support\SystemStatus\SystemCheck;
use App\Support\SystemStatus\SystemHeartbeat;
use App\Support\SystemStatus\SystemStatus;
use App\Support\SystemStatus\SystemStatusAlerts;
use App\Support\SystemStatus\SystemStatusTexts;
use App\Support\SystemStatus\SystemStatusWatchdog;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Exception\TransportException;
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

    /** @var array<int, array{0: string, 1: string, 2: array<int, string>}> E-mails delivered by flakyMail(). */
    public static array $delivered = [];

    /**
     * @description Replaces the mailer: every e-mail is either refused with the error the callback
     *   returns, or delivered (recorded in $delivered as [kind, recipient, keys]).
     * @param \Closure(string): (\Throwable|null) $failure Error for a recipient address, null = delivered.
     * @return void
     */
    private function flakyMail(\Closure $failure): void
    {
        self::$delivered = [];
        Mail::shouldReceive('to')->andReturnUsing(fn (string $address) => new class($address, $failure)
        {
            public function __construct(private string $address, private \Closure $failure)
            {
            }

            public function send(SystemStatusAlertMail $mail): void
            {
                $error = ($this->failure)($this->address);
                if ($error !== null) {
                    throw $error;
                }
                SystemStatusRunTest::$delivered[] = [$mail->kind, $this->address, $mail->keys];
            }
        });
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
     *   (and so no resolved e-mail either), after it again. The state records who was told.
     * @input Runs: fail, fail, ok, warn, fail (cooldown), ok, 61 min later fail.
     * @output Mails: problem [fake]; -; resolved [fake]; -; -; -; problem [fake]; the state follows.
     */
    public function test_one_email_per_problem(): void
    {
        $me = $this->optIn($this->sysadmin());

        $this->assertSame(['fake' => [$me->id]], $this->runWith(CheckResult::fail('down'))->open_alerts['open']);
        $this->assertSame([['problem', $me->user_email, ['fake']]], $this->sentMails());

        $this->assertSame(['fake' => [$me->id]], $this->runWith(CheckResult::fail('down'))->open_alerts['open']);
        $this->assertCount(1, $this->sentMails());

        $this->assertSame(['open' => [], 'resolved' => [], 'undelivered' => 0], $this->runWith(null)->open_alerts);
        $this->assertSame(['resolved', $me->user_email, ['fake']], $this->sentMails()[1]);

        $this->runWith(CheckResult::warn('slow'));
        $this->assertSame([], $this->runWith(CheckResult::fail('down'))->open_alerts['open']);
        $this->runWith(null);
        $this->assertCount(2, $this->sentMails());

        $this->travel(61)->minutes();
        $this->assertSame(['fake' => [$me->id]], $this->runWith(CheckResult::fail('down'))->open_alerts['open']);
        $this->assertSame(['problem', $me->user_email, ['fake']], $this->sentMails()[2]);
    }

    /**
     * @description Nobody switched the e-mails on: nothing is sent, the problem is still tracked
     *   (told to nobody) and nothing waits.
     * @input A sysadmin with the choice off; a failing run.
     * @output No e-mail; open fake = []; undelivered 0.
     */
    public function test_no_recipient_no_email(): void
    {
        $this->sysadmin();

        $state = $this->runWith(CheckResult::fail('down'))->open_alerts;
        $this->assertSame(['fake' => []], $state['open']);
        $this->assertSame(0, $state['undelivered']);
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
     * @description An e-mail that was not delivered is never marked as sent: the next run sends it
     *   again (problem and resolved alike) until it is delivered; the number waiting is stored and
     *   reported by the mail check.
     * @input Mail server down: a failing run; mail server up: failing run; mail server down: ok run;
     *   up again: ok run; another ok run.
     * @output Nothing, undelivered 1, mail check warn alerts_undelivered (1); problem delivered,
     *   undelivered 0; nothing, resolved waiting for me, undelivered 1; resolved delivered, nothing
     *   waits; nothing more.
     */
    public function test_an_undelivered_email_is_sent_again(): void
    {
        $me = $this->optIn($this->sysadmin());
        config(['mail.default' => 'smtp']);
        $down = true;
        $this->flakyMail(function () use (&$down) {
            return $down ? new TransportException('Connection could not be established.') : null;
        });

        $state = $this->runWith(CheckResult::fail('down'))->open_alerts;
        $this->assertSame([], self::$delivered);
        $this->assertSame(['fake' => []], $state['open']);
        $this->assertSame(1, $state['undelivered']);
        $this->assertSame(1, MailCheck::undeliveredAlerts());
        $this->assertSame(['alerts_undelivered', ['count' => 1, 'mailer' => 'smtp']], [(new MailCheck())->run()->code, (new MailCheck())->run()->values]);

        $down = false;
        $state = $this->runWith(CheckResult::fail('down'))->open_alerts;
        $this->assertSame([['problem', $me->user_email, ['fake']]], self::$delivered);
        $this->assertSame(['fake' => [$me->id]], $state['open']);
        $this->assertSame(0, $state['undelivered']);

        $down = true;
        $state = $this->runWith(null)->open_alerts;
        $this->assertCount(1, self::$delivered);
        $this->assertSame(['open' => [], 'resolved' => ['fake' => [$me->id]], 'undelivered' => 1], $state);

        $down = false;
        $this->assertSame(['open' => [], 'resolved' => [], 'undelivered' => 0], $this->runWith(null)->open_alerts);
        $this->assertSame(['resolved', $me->user_email, ['fake']], self::$delivered[1]);
        $this->runWith(null);
        $this->assertCount(2, self::$delivered);
    }

    /**
     * @description A mail server that does not answer stops the sending of the run after the first
     *   attempt (the run is not held for every recipient) - all wait for the next run; an error of
     *   one e-mail (not of the server) does not stop the others. Each logged with the class only.
     * @input Two recipients; the server down; then the e-mail to the first one fails by itself.
     * @output One attempt, undelivered 2, one log line; then the second delivered, the first waits
     *   (undelivered 1); then both told.
     */
    public function test_a_mail_server_outage_stops_the_sending_of_the_run(): void
    {
        $a = $this->optIn($this->sysadmin(['user_email' => 'a@example.com']));
        $b = $this->optIn($this->sysadmin(['user_email' => 'b@example.com']));
        $attempts = 0;
        $mode = 'down';
        $this->flakyMail(function (string $address) use (&$attempts, &$mode) {
            $attempts++;

            return match (true) {
                $mode === 'down' => new TransportException('timeout'),
                $mode === 'a' && $address === 'a@example.com' => new \RuntimeException('rendering'),
                default => null,
            };
        });
        Log::shouldReceive('stack')->twice()->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('System status e-mails were not sent - the mail server does not answer (Symfony\Component\Mailer\Exception\TransportException); the next run tries again.');
        Log::shouldReceive('warning')->once()->with('System status e-mail was not sent (RuntimeException); the next run tries again.');

        $this->assertSame(2, $this->runWith(CheckResult::fail('down'))->open_alerts['undelivered']);
        $this->assertSame(1, $attempts);

        $mode = 'a';
        $state = $this->runWith(CheckResult::fail('down'))->open_alerts;
        $this->assertSame([['problem', 'b@example.com', ['fake']]], self::$delivered);
        $this->assertSame(['fake' => [$b->id]], $state['open']);
        $this->assertSame(1, $state['undelivered']);

        $mode = 'up';
        $this->assertSame(['fake' => [$a->id, $b->id]], $this->runWith(CheckResult::fail('down'))->open_alerts['open']);
        $this->assertSame(['problem', 'a@example.com', ['fake']], self::$delivered[1]);
    }

    /**
     * @description A sysadmin who switches the e-mails on during a problem gets its problem e-mail
     *   (and later the resolved one); the others are not told twice. One who switches them off
     *   during a problem gets no resolved e-mail.
     * @input a on; a failing run; b on; a failing run; a off; an ok run.
     * @output a: problem; b: problem (2nd run, a nothing); resolved to b only; nothing waits.
     */
    public function test_switching_the_emails_on_or_off_during_a_problem(): void
    {
        $a = $this->optIn($this->sysadmin(['user_email' => 'a@example.com']));
        $this->runWith(CheckResult::fail('down'));
        $b = $this->optIn($this->sysadmin(['user_email' => 'b@example.com']));
        $this->runWith(CheckResult::fail('down'));

        $this->assertSame([['problem', 'a@example.com', ['fake']], ['problem', 'b@example.com', ['fake']]], $this->sentMails());

        DB::table('users')->where('id', $a->id)->update(['notify_system_status' => false]);
        $this->assertSame(['open' => [], 'resolved' => [], 'undelivered' => 0], $this->runWith(null)->open_alerts);
        $this->assertSame([['resolved', 'b@example.com', ['fake']]], array_slice($this->sentMails(), 2));
    }

    /**
     * @description A check failing again before its resolved e-mail got out: the account still
     *   knows it as a problem - nothing is sent while it fails (also when it opens again after the
     *   cooldown, no second problem e-mail), the resolved e-mail goes out once it works.
     * @input Me told; ok run with the mail server down; failing run (cooldown); 61 min later a
     *   failing run; an ok run.
     * @output Resolved waits; held (no e-mail, still waiting); opened again with me told, no e-mail;
     *   resolved delivered; 2 e-mails in all (problem, resolved).
     */
    public function test_a_check_failing_again_before_its_resolved_email(): void
    {
        $me = $this->optIn($this->sysadmin());
        $down = false;
        $this->flakyMail(function () use (&$down) {
            return $down ? new TransportException('timeout') : null;
        });
        $this->runWith(CheckResult::fail('down'));

        $down = true;
        $this->assertSame(['fake' => [$me->id]], $this->runWith(null)->open_alerts['resolved']);
        $down = false;
        $state = $this->runWith(CheckResult::fail('down'))->open_alerts;
        $this->assertSame(['open' => [], 'resolved' => ['fake' => [$me->id]], 'undelivered' => 0], $state);

        $this->travel(61)->minutes();
        $state = $this->runWith(CheckResult::fail('down'))->open_alerts;
        $this->assertSame(['open' => ['fake' => [$me->id]], 'resolved' => [], 'undelivered' => 0], $state);
        $this->assertCount(1, self::$delivered);

        $this->runWith(null);
        $this->assertSame([['problem', $me->user_email, ['fake']], ['resolved', $me->user_email, ['fake']]], self::$delivered);
    }

    /**
     * @description Recipients that cannot be read never break the run: nothing is marked as sent,
     *   the state stays and at least 1 e-mail is reported as waiting; logged with the class only.
     * @input A failing run delivered; the roles table gone; an ok run.
     * @output Run stored; resolved waiting for me; undelivered 1; one log line.
     */
    public function test_unreadable_recipients_do_not_break_the_run(): void
    {
        $me = $this->optIn($this->sysadmin());
        $this->runWith(CheckResult::fail('down'));
        Log::shouldReceive('stack')->once()->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('System status e-mail: the recipients cannot be read (Illuminate\Database\QueryException).');
        Schema::drop('user_roles');

        $state = $this->runWith(null)->open_alerts;

        $this->assertSame(['open' => [], 'resolved' => ['fake' => [$me->id]], 'undelivered' => 1], $state);
        $this->assertSame(2, CoreSystemCheck::count());
    }

    /**
     * @description The stored alert state is read defensively: nothing / a scalar = empty; the list
     *   of keys of the format before 0364 = open problems told to nobody; bad keys, ids and counts
     *   are dropped; ids unique and sorted. A new run starts from the state of the previous one.
     * @input null, 'x', ['fake', 5], a messy state; a stored previous state and a run.
     * @output The normalised states; the run carries the previous state on.
     */
    public function test_the_alert_state_is_read_defensively(): void
    {
        $empty = ['open' => [], 'resolved' => [], 'undelivered' => 0];
        $this->assertSame($empty, SystemStatusAlerts::state(null));
        $this->assertSame($empty, SystemStatusAlerts::state('x'));
        $this->assertSame(['open' => ['fake' => []], 'resolved' => [], 'undelivered' => 0], SystemStatusAlerts::state(['fake', 5]));
        $this->assertSame(
            ['open' => ['a' => [2, 7], 'b' => []], 'resolved' => ['c' => [3]], 'undelivered' => 0],
            SystemStatusAlerts::state([
                'open'        => ['a' => [7, '2', 2, -1, 'x', 1.5], 'b' => 'not a list', 0 => [1], '' => [1]],
                'resolved'    => ['c' => ['3']],
                'undelivered' => 'many',
            ])
        );
        $this->assertSame(['open' => [], 'resolved' => [], 'undelivered' => 4], SystemStatusAlerts::state(['open' => 'x', 'undelivered' => '4']));
        $this->assertSame(0, SystemStatusAlerts::state(['undelivered' => -3])['undelivered']);

        CoreSystemCheck::create(['status' => 'fail', 'trigger' => 'schedule', 'checks' => [], 'duration_ms' => 1, 'open_alerts' => ['open' => ['fake' => [99]], 'resolved' => [], 'undelivered' => 0]]);
        $state = $this->runWith(CheckResult::fail('down'))->open_alerts;
        $this->assertSame(['fake' => [99]], $state['open']);
        Mail::assertNothingSent();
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
     *   missing in the result shown as '?', an age of 0 as '<1' (never "0 min ago").
     * @input label(database), label(some_new_check); describe of known, crashed, unknown, bool,
     *   missing values; report ok 0 / 4 minutes, backups 0 h with 0 h copy, a count of 0 (no age).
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
        $this->assertSame('Delivered <1 min ago.', SystemStatusTexts::describe(['key' => 'report', 'code' => 'ok', 'values' => ['minutes' => 0]]));
        $this->assertSame('Delivered 4 min ago.', SystemStatusTexts::describe(['key' => 'report', 'code' => 'ok', 'values' => ['minutes' => 4]]));
        $this->assertSame('Newest <1 h ago (3 kept), copied outside the server <1 h ago.', SystemStatusTexts::describe(['key' => 'backups', 'code' => 'ok', 'values' => ['hours' => 0, 'count' => 3, 'remote_hours' => 0]]));
        $this->assertSame('Newest 5 h ago (0 kept), copied outside the server 5 h ago.', SystemStatusTexts::describe(['key' => 'backups', 'code' => 'ok', 'values' => ['hours' => 5, 'count' => 0, 'remote_hours' => 5]]));
        foreach (array_keys(SystemStatusTexts::RESULTS) as $key) {
            $this->assertMatchesRegularExpression('/^(\*|[a-z_]+)\.[a-z_]+$/', $key);
        }
    }

    // ── command, scheduler, heartbeat ───────────────────────────────────────────

    /**
     * @description `php artisan system:check` stores a scheduled run, prints one line per check and
     *   the overall state, and exits 1 on a failure, 0 otherwise; with --manual the run is "by hand"
     *   (deploy.sh report-to).
     * @input Fake check ok; then failing; then --manual.
     * @output Exit 0 with 'OK    fake' and 'Overall: ok'; exit 1 with 'FAIL  fake  down'; 3 runs:
     *   schedule, schedule, manual.
     */
    public function test_the_command(): void
    {
        $this->artisan('system:check')->expectsOutputToContain('OK    fake')->expectsOutputToContain('Overall: ok')->assertExitCode(0);
        FakeSystemCheck::$result = CheckResult::fail('down');
        $this->artisan('system:check')->expectsOutputToContain('FAIL  fake           down')->assertExitCode(1);

        $this->artisan('system:check --manual')->assertExitCode(1);
        $this->assertSame(['schedule', 'schedule', 'manual'], CoreSystemCheck::orderBy('id')->pluck('trigger')->all());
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

    /**
     * @description Two runs at once store their results and send their e-mails one after another:
     *   the second starts from the state of the first (no problem opened twice, no state without
     *   it - so no resolved e-mail lost); the lock is released after the run.
     * @input Me opted in; the lock is granted only after another run (fake failing, told to me) was
     *   stored meanwhile; this run: fake failing.
     * @output No e-mail (I was told by the other run); the state of this run: fake told to me.
     */
    public function test_runs_are_stored_one_at_a_time(): void
    {
        $me = $this->optIn($this->sysadmin());
        $lock = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->once()->with(SystemStatus::RUN_LOCK_WAIT)->andReturnUsing(function () use ($me) {
            CoreSystemCheck::create(['status' => 'fail', 'trigger' => 'manual', 'duration_ms' => 1,
                'checks' => [['key' => 'fake', 'status' => 'fail', 'code' => 'down', 'values' => []]],
                'open_alerts' => ['open' => ['fake' => [$me->id]], 'resolved' => [], 'undelivered' => 0]]);

            return true;
        });
        $lock->shouldReceive('release')->once()->andReturn(true);
        Cache::shouldReceive('lock')->once()->with(SystemStatus::RUN_LOCK, SystemStatus::RUN_LOCK_SECONDS)->andReturn($lock);

        $run = $this->runWith(CheckResult::fail('down'));

        Mail::assertNothingSent();
        $this->assertSame(['fake' => [$me->id]], $run->fresh()->open_alerts['open']);
    }

    /**
     * @description Without the lock the run is stored anyway: another run holding it too long (a
     *   line in the server log), the cache down, a lock that cannot be released.
     * @input block() times out; Cache::lock throws; release() throws.
     * @output 3 runs stored; one log line.
     */
    public function test_a_run_is_stored_without_the_lock(): void
    {
        Log::shouldReceive('stack')->once()->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('System checks: another run held the lock too long - the run is stored without it.');
        $slow = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $slow->shouldReceive('block')->once()->andThrow(new \Illuminate\Contracts\Cache\LockTimeoutException());
        $slow->shouldNotReceive('release');
        $broken = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $broken->shouldReceive('block')->once()->andReturn(true);
        $broken->shouldReceive('release')->once()->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('lock')->times(3)->andReturn($slow, new class {
            public function block(): bool
            {
                throw new \RuntimeException('redis down');
            }
        }, $broken);

        $this->runWith(null);
        $this->runWith(null);
        $this->runWith(null);

        $this->assertSame(3, CoreSystemCheck::count());
    }

    // ── backup of the scheduler (watchdog) ──────────────────────────────────────

    /**
     * @description The queue worker runs the checks when the scheduler stopped: no run at all or a
     *   newest run older than `stale_after_minutes` is first only noted; still so 5 minutes later =
     *   a run with the trigger `watchdog` (its e-mail goes out like any other) and a line in the
     *   server log; a fresh run = nothing; the note is forgotten after the run, so the next stop
     *   waits its grace again.
     * @input No run (noticed); 4 min later; 5 min after the note; then fresh; 31 min later; 5 min
     *   later; me opted in, fake failing.
     * @output false, false, run (watchdog) + problem e-mail; false; false (noticed again); run; 2 log lines.
     */
    public function test_the_worker_runs_the_checks_when_the_scheduler_stopped(): void
    {
        $me = $this->optIn($this->sysadmin());
        FakeSystemCheck::$result = CheckResult::fail('down');
        Log::shouldReceive('stack')->twice()->andReturnSelf();
        Log::shouldReceive('warning')->twice()->with('System checks were run by the queue worker - the scheduler has not run them for 30 minutes.');

        $this->assertFalse(SystemStatusWatchdog::check());
        $this->travel(4)->minutes();
        $this->assertFalse(SystemStatusWatchdog::check());
        $this->assertSame(0, CoreSystemCheck::count());

        $this->travel(1)->minutes();
        $this->assertTrue(SystemStatusWatchdog::check());
        $this->assertSame(['watchdog'], CoreSystemCheck::pluck('trigger')->all());
        $this->assertSame([['problem', $me->user_email, ['fake']]], $this->sentMails());
        $this->assertNull(Cache::get(SystemStatusWatchdog::NOTICED));

        $this->assertFalse(SystemStatusWatchdog::check());

        $this->travel(31)->minutes();
        $this->assertFalse(SystemStatusWatchdog::check());
        $this->travel(5)->minutes();
        $this->assertTrue(SystemStatusWatchdog::check());
        $this->assertSame(2, CoreSystemCheck::where('trigger', 'watchdog')->count());
        $this->assertCount(1, $this->sentMails());
    }

    /**
     * @description No false alarm after an outage of the whole server: the worker starts before
     *   the scheduler (both beats old, the last run hours old) - the grace gives the scheduler time;
     *   when the backup then runs, the scheduler check is ok and no e-mail goes out.
     * @input Last run and both beats 2 h old; real checks QueueWorker + Scheduler; me opted in; the
     *   worker asks for a job; the scheduler beats every minute; 5 min later the worker asks again.
     * @output No run at first; then a watchdog run, scheduler ok, no e-mail.
     */
    public function test_no_false_alarm_after_an_outage_of_the_server(): void
    {
        $this->optIn($this->sysadmin());
        config(['system_status.checks' => [\App\Support\SystemStatus\Checks\QueueWorkerCheck::class, \App\Support\SystemStatus\Checks\SchedulerCheck::class], 'queue.default' => 'database']);
        $old = CoreSystemCheck::create(['status' => 'ok', 'trigger' => 'schedule', 'checks' => [], 'duration_ms' => 1]);
        $old->created_at = now()->subHours(2);
        $old->save();
        DB::table('core_system_heartbeats')->insert([['name' => 'queue', 'beat_at' => now()->subHours(2)], ['name' => 'scheduler', 'beat_at' => now()->subHours(2)]]);

        SystemHeartbeat::resetThrottle();
        event(new JobPopping('database', 'default'));
        $this->assertSame(1, CoreSystemCheck::count());

        for ($minute = 1; $minute <= 5; $minute++) {
            $this->travel(1)->minutes();
            SystemHeartbeat::touch(SystemHeartbeat::SCHEDULER);
        }
        SystemHeartbeat::resetThrottle();
        event(new JobPopping('database', 'default'));

        $run = CoreSystemCheck::orderByDesc('id')->first();
        $this->assertSame('watchdog', $run->trigger);
        $this->assertSame('ok', $run->status);
        Mail::assertNothingSent();
    }

    /**
     * @description The beat of the worker starts the backup: a JobPopping with the scheduler
     *   stopped notes it, 5 minutes later runs the checks.
     * @input No run; JobPopping; 5 min later JobPopping.
     * @output A queue beat and no run; then a run with the trigger watchdog.
     */
    public function test_the_beat_of_the_worker_starts_the_backup(): void
    {
        SystemHeartbeat::resetThrottle();
        event(new JobPopping('database', 'default'));
        $this->assertSame(0, SystemHeartbeat::ageMinutes(SystemHeartbeat::QUEUE));
        $this->assertSame(0, CoreSystemCheck::count());

        $this->travel(5)->minutes();
        SystemHeartbeat::resetThrottle();
        event(new JobPopping('database', 'default'));
        $this->assertSame(['watchdog'], CoreSystemCheck::pluck('trigger')->all());
    }

    /**
     * @description One worker at a time: a lock held by another worker = nothing; a cache that is
     *   down = no grace and the checks run anyway (better twice than never); a lock that cannot be
     *   released or a note that cannot be forgotten expire by themselves.
     * @input Grace over, lock taken; the whole cache throws; a lock whose release throws and a
     *   forget that throws.
     * @output false, no run; true, a run; true, a run.
     */
    public function test_the_backup_runs_on_one_worker_at_a_time(): void
    {
        $this->assertFalse(SystemStatusWatchdog::check());
        $this->travel(5)->minutes();
        $other = Cache::lock(SystemStatusWatchdog::LOCK, 60);
        $this->assertTrue($other->get());
        $this->assertFalse(SystemStatusWatchdog::check());
        $this->assertSame(0, CoreSystemCheck::count());
        $other->release();

        Cache::shouldReceive('add')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('lock')->twice()->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('forget')->andThrow(new \RuntimeException('redis down'));
        $this->assertTrue(SystemStatusWatchdog::check());
        $this->assertSame(1, CoreSystemCheck::count());

        $this->travel(31)->minutes();
        $lock = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once()->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('lock')->once()->with(SystemStatusWatchdog::LOCK, SystemStatusWatchdog::LOCK_SECONDS)->andReturn($lock);
        Cache::shouldReceive('lock')->once()->with(SystemStatus::RUN_LOCK, SystemStatus::RUN_LOCK_SECONDS)->andThrow(new \RuntimeException('redis down'));
        $this->assertTrue(SystemStatusWatchdog::check());
        $this->assertSame(2, CoreSystemCheck::count());
    }

    /**
     * @description The backup never stops the worker: an error (the runs cannot be read) is
     *   written to the server log with its class only.
     * @input The table of the runs gone.
     * @output false; one log line.
     */
    public function test_the_backup_never_breaks_the_worker(): void
    {
        Schema::drop('core_system_checks');
        Log::shouldReceive('stack')->once()->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('System checks by the queue worker failed (Illuminate\Database\QueryException).');

        $this->assertFalse(SystemStatusWatchdog::check());
    }

    /**
     * @description The mail check of a run tells the state after its e-mails: waiting alerts
     *   delivered by the run = ok in the same run; alerts the run could not deliver = warning in
     *   the same run (not one run later).
     * @input Checks fake + mail (smtp); mail server down, failing run; up, failing run; ok run.
     * @output Run 1: mail warn alerts_undelivered {count 1}, status fail; run 2: mail ok; run 3: mail ok.
     */
    public function test_the_mail_check_tells_the_state_after_the_emails(): void
    {
        $this->optIn($this->sysadmin());
        config(['system_status.checks' => [FakeSystemCheck::class, MailCheck::class], 'mail.default' => 'smtp']);
        $down = true;
        $this->flakyMail(function () use (&$down) {
            return $down ? new TransportException('timeout') : null;
        });
        $mail = fn (CoreSystemCheck $run) => collect($run->fresh()->checks)->firstWhere('key', 'mail');

        $first = $this->runWith(CheckResult::fail('down'));
        $this->assertSame(['warn', 'alerts_undelivered', ['count' => 1, 'mailer' => 'smtp']], array_values(array_intersect_key($mail($first), array_flip(['status', 'code', 'values']))));
        $this->assertSame('fail', $first->fresh()->status);

        $down = false;
        $this->assertSame('ok', $mail($this->runWith(CheckResult::fail('down')))['status']);
        $this->assertSame('ok', $mail($this->runWith(null))['status']);
        $this->assertSame('ok', CoreSystemCheck::orderByDesc('id')->first()->status);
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
