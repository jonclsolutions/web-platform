<?php

/**
 * @file ServerAlertsTest.php
 * @path api/tests/Apps/JsServers/Feature/ServerAlertsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The e-mails of JS Servery (ServerAlerts, ServerAlertMail, SendAlertsCommand): who
 *   gets them; one e-mail per problem (a failing check, a silent server) and one when it is gone;
 *   one e-mail naming every server; no false alarm after an outage of the central installation;
 *   blocked / deleted servers; nothing lost (undelivered again, the mail server down, held
 *   problems, the cooldown, the cache down, the lock); the content of the e-mail; the command and
 *   the schedule; the badge; the migration.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\JsServers\Feature;

use App\Apps\JsServers\Mail\ServerAlertMail;
use App\Apps\JsServers\Models\JsServersAlert;
use App\Apps\JsServers\Models\JsServersRecipient;
use App\Apps\JsServers\Models\JsServersReport;
use App\Apps\JsServers\Models\JsServersServer;
use App\Apps\JsServers\Services\JsServersNotificationSource;
use App\Apps\JsServers\Support\ServerAlerts;
use App\Models\Core\CoreSecuritySetting;
use App\Models\User;
use App\Services\Notifications\NotificationContext;
use App\Support\Apps\AppRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * @description ServerAlerts and everything around it.
 */
class ServerAlertsTest extends TestCase
{
    /** @var array<int, array{0: string, 1: string, 2: array<int, string>}> E-mails delivered by flakyMail(). */
    public static array $delivered = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
        Mail::fake();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────

    /**
     * @description A registered server.
     * @param string $suffix Distinct part of the id / domain.
     * @param array<string, mixed> $attributes Other columns.
     * @return JsServersServer
     */
    private function server(string $suffix = 'aaaa', array $attributes = []): JsServersServer
    {
        $server = new JsServersServer(['name' => "Klient {$suffix}", 'domain' => "{$suffix}.cz"]);
        $server->forceFill(['report_id' => 'srv_' . str_pad($suffix, 24, '0', STR_PAD_LEFT), 'secret' => str_repeat('ab', 32)] + $attributes)->save();

        return $server;
    }

    /**
     * @description A report of the server came (as ReportReceiver stores it): every check named
     *   fails / warns, `database` is ok.
     * @param JsServersServer $server The server.
     * @param array<int, string> $failing Keys of the failing checks.
     * @param Carbon|null $at Time it came (null = now).
     * @param array<int, string> $warnings Keys of the warning checks.
     * @return void
     */
    private function reported(JsServersServer $server, array $failing = [], ?Carbon $at = null, array $warnings = []): void
    {
        $at ??= now();
        $checks = [['key' => 'database', 'status' => 'ok', 'code' => 'ok', 'values' => ['ms' => 4, 'driver' => 'mysql']]];
        foreach ($failing as $key) {
            $checks[] = ['key' => $key, 'status' => 'fail', 'code' => $key === 'disk_space' ? 'low' : 'down', 'values' => ['free_percent' => 3.5, 'free_gb' => 2.1]];
        }
        foreach ($warnings as $key) {
            $checks[] = ['key' => $key, 'status' => 'warn', 'code' => 'slow', 'values' => ['ms' => 150]];
        }
        $status = $failing ? 'fail' : ($warnings ? 'warn' : 'ok');
        JsServersReport::query()->create([
            'server_id' => $server->id, 'nonce' => bin2hex(random_bytes(16)), 'received_at' => $at, 'status' => $status,
            'trigger' => 'schedule', 'run_id' => random_int(1, 9999), 'run_at' => $at, 'duration_ms' => 300, 'version' => '2026.12.1',
            'environment' => 'production', 'checks' => $checks, 'failed' => count($failing), 'warnings' => count($warnings),
        ]);
        $server->forceFill([
            'last_report_at' => $at, 'last_status' => $status, 'last_version' => '2026.12.1',
            'last_failed' => count($failing), 'last_warnings' => count($warnings),
        ])->save();
    }

    /**
     * @description Switches the e-mails of JS Servery on for an account.
     * @param User $user Account.
     * @return User The same account.
     */
    private function optIn(User $user): User
    {
        JsServersRecipient::query()->create(['user_id' => $user->id]);

        return $user;
    }

    /**
     * @description The evaluation has run without a pause for an hour (a silent server may open).
     * @return void
     */
    private function watching(): void
    {
        Cache::put(ServerAlerts::WATCHING_KEY, now()->subHour()->getTimestamp(), now()->addDay());
        Cache::put(ServerAlerts::LAST_RUN_KEY, now()->subMinutes(5)->getTimestamp(), now()->addDay());
    }

    /**
     * @description One evaluation.
     * @return int|null Undelivered e-mails (null = another run in progress).
     */
    private function runAlerts(): ?int
    {
        return app(ServerAlerts::class)->run();
    }

    /**
     * @description E-mails sent so far (Mail::fake), as [kind, recipient, keys].
     * @return array<int, array{0: string, 1: string, 2: array<int, string>}>
     */
    private function sentMails(): array
    {
        return Mail::sent(ServerAlertMail::class)
            ->map(fn (ServerAlertMail $mail) => [$mail->kind, $mail->to[0]['address'], $mail->keys()])
            ->values()->all();
    }

    /**
     * @description The last e-mail sent (Mail::fake).
     * @return ServerAlertMail
     */
    private function lastMail(): ServerAlertMail
    {
        return Mail::sent(ServerAlertMail::class)->last();
    }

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

            public function send(ServerAlertMail $mail): void
            {
                $error = ($this->failure)($this->address);
                if ($error !== null) {
                    throw $error;
                }
                ServerAlertsTest::$delivered[] = [$mail->kind, $this->address, $mail->keys()];
            }
        });
    }

    /**
     * @description The stored state of a server ([open, resolved]), null when no row.
     * @param JsServersServer|int $server The server or its id.
     * @return array{0: array<string, array<int, int>>, 1: array<string, array<int, int>>}|null
     */
    private function stateOf(JsServersServer|int $server): ?array
    {
        $alert = JsServersAlert::query()->where('server_id', is_int($server) ? $server : $server->id)->first();

        return $alert === null ? null : [ServerAlerts::state($alert)['open'], ServerAlerts::state($alert)['resolved']];
    }

    // ── recipients ──────────────────────────────────────────────────────────────

    /**
     * @description Only sysadmins who switched the e-mails on, are active, not blocked, not deleted
     *   and allowed by the e-mail policy get them - never another account with the choice on.
     * @input Sysadmins: on (a), off, on + blocked, on + not activated, on + other domain, on +
     *   deleted; an account with every permission and the choice on; primary domain company.cz.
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
        $this->optIn($this->sysadmin(['user_email' => 'gone@company.cz']))->delete();
        $this->optIn($this->userWith(['view-core', 'sysadmin', 'view-js-servers'], ['user_email' => 'admin@company.cz']));

        $this->assertSame([$a->id], ServerAlerts::recipients()->pluck('id')->all());
    }

    // ── problems ────────────────────────────────────────────────────────────────

    /**
     * @description One e-mail per problem: a failing check is e-mailed and stays open (the row
     *   keeps the name and domain), the same failure again sends nothing, a warning instead of it =
     *   it is gone: the resolved e-mail and the row is removed; nothing more after.
     * @input me on; a report with disk_space failing; run; run; a report with a warning; run; run.
     * @output problem [id:disk_space], open {disk_space: [me]}; -; resolved; no row; -.
     */
    public function test_one_email_per_problem_and_one_when_it_is_gone(): void
    {
        $me = $this->optIn($this->sysadmin());
        $server = $this->server();
        $this->reported($server, ['disk_space']);

        $this->assertSame(0, $this->runAlerts());
        $this->assertSame([['problem', $me->user_email, ["{$server->id}:disk_space"]]], $this->sentMails());
        $this->assertSame([['disk_space' => [$me->id]], []], $this->stateOf($server));
        $alert = JsServersAlert::query()->first();
        $this->assertSame(['Klient aaaa', 'aaaa.cz'], [$alert->name, $alert->domain]);
        $this->assertSame('Only 3.5 % free (2.1 GB).', $this->lastMail()->servers[0]['items'][0]['text']);

        $this->runAlerts();
        $this->assertCount(1, $this->sentMails());

        $this->reported($server, [], null, ['cache']);
        $this->assertSame(0, $this->runAlerts());
        $this->assertSame(['resolved', $me->user_email, ["{$server->id}:disk_space"]], $this->sentMails()[1]);
        $this->assertSame('Works again.', $this->lastMail()->servers[0]['items'][0]['text']);
        $this->assertNull($this->stateOf($server));

        $this->runAlerts();
        $this->assertCount(2, $this->sentMails());
    }

    /**
     * @description One e-mail names every server with a new problem (by id); warnings, servers that
     *   never reported, blocked and ok servers are not in it.
     * @input me on; a: disk_space + queue_worker fail; b: database fails; c ok; d warns; e never
     *   reported; f blocked with a failing report.
     * @output One problem e-mail [a:disk_space, a:queue_worker, b:database], subject "New problems
     *   on 2 servers"; rows for a and b only.
     */
    public function test_one_email_names_every_server(): void
    {
        $me = $this->optIn($this->sysadmin());
        $a = $this->server('aaaa');
        $this->reported($a, ['disk_space', 'queue_worker']);
        $b = $this->server('bbbb');
        $this->reported($b, ['database']);
        $this->reported($this->server('cccc'));
        $this->reported($this->server('dddd'), [], null, ['cache']);
        $this->server('eeee');
        $f = $this->server('ffff', ['is_blocked' => true]);
        $this->reported($f, ['disk_space']);

        $this->runAlerts();

        $this->assertSame([['problem', $me->user_email, ["{$a->id}:disk_space", "{$a->id}:queue_worker", "{$b->id}:database"]]], $this->sentMails());
        $this->assertSame('[JS Servery] New problems on 2 servers', $this->lastMail()->envelope()->subject);
        $this->assertSame([$a->id, $b->id], JsServersAlert::query()->orderBy('server_id')->pluck('server_id')->all());
    }

    /**
     * @description A silent server (last report older than 30 minutes) is a problem; its failing
     *   checks stay open while it is silent - also when its last report is gone; when it reports
     *   again everything that is fine is resolved ("Reports again.", "Works again.").
     * @input me on; the evaluation watching for an hour; a report with disk_space failing 31 minutes
     *   ago; run; the report deleted; run; a fresh ok report; run.
     * @output problem [id:disk_space, id:_silent] ("No report for 31 minutes …"); nothing, both
     *   still open; resolved [both] with their texts; no row.
     */
    public function test_a_silent_server(): void
    {
        $me = $this->optIn($this->sysadmin());
        $server = $this->server();
        $this->reported($server, ['disk_space'], now()->subMinutes(31));
        $this->watching();

        $this->runAlerts();
        $this->assertSame([['problem', $me->user_email, ["{$server->id}:disk_space", "{$server->id}:_silent"]]], $this->sentMails());
        $items = $this->lastMail()->servers[0]['items'];
        $this->assertSame('Silent', $items[1]['label']);
        $this->assertStringStartsWith('No report for 31 minutes - the last one at ', $items[1]['text']);
        $this->assertSame('[JS Servery] New problem: Klient aaaa', $this->lastMail()->envelope()->subject);

        JsServersReport::query()->delete();
        $this->runAlerts();
        $this->assertCount(1, $this->sentMails());
        $this->assertSame([['disk_space' => [$me->id], '_silent' => [$me->id]], []], $this->stateOf($server));

        $this->reported($server);
        $this->runAlerts();
        $this->assertSame(['resolved', $me->user_email, ["{$server->id}:disk_space", "{$server->id}:_silent"]], $this->sentMails()[1]);
        $this->assertSame(['Works again.', 'Reports again.'], array_column($this->lastMail()->servers[0]['items'], 'text'));
        $this->assertNull($this->stateOf($server));
    }

    /**
     * @description No false alarm after an outage of the central installation: after a pause of the
     *   evaluation longer than 15 minutes no new silent problem opens until it has run for 30
     *   minutes without a pause; an open silent problem stays meanwhile and closes when its server
     *   reports; a failing check is e-mailed at once.
     * @input me on; quiet: silent 45 min; known: silent with its silent problem told to me; other:
     *   ok; the last run 40 minutes ago; runs every 5 minutes; other fails a check at +5; known
     *   reports from +10 on.
     * @output +0: nothing; +5: problem [other:disk_space]; +10: resolved [known:_silent]; +15 to +25:
     *   nothing; +30: problem [quiet:_silent].
     */
    public function test_no_false_alarm_after_an_outage_of_the_central_installation(): void
    {
        $me = $this->optIn($this->sysadmin());
        $quiet = $this->server('aaaa');
        $this->reported($quiet, [], now()->subMinutes(45));
        $known = $this->server('bbbb');
        $this->reported($known, [], now()->subHours(2));
        JsServersAlert::query()->create(['server_id' => $known->id, 'name' => $known->name, 'domain' => $known->domain, 'open' => ['_silent' => [$me->id]], 'resolved' => []]);
        $other = $this->server('cccc');
        $this->reported($other);
        Cache::put(ServerAlerts::LAST_RUN_KEY, now()->subMinutes(40)->getTimestamp(), now()->addDay());
        Cache::put(ServerAlerts::WATCHING_KEY, now()->subDay()->getTimestamp(), now()->addDay());

        $this->runAlerts();
        $this->assertSame([], $this->sentMails());
        $this->assertSame([['_silent' => [$me->id]], []], $this->stateOf($known));
        $this->assertNull($this->stateOf($quiet));

        $this->travel(5)->minutes();
        $this->reported($other, ['disk_space']);
        $this->runAlerts();
        $this->assertSame([['problem', $me->user_email, ["{$other->id}:disk_space"]]], $this->sentMails());

        $this->travel(5)->minutes();
        $this->reported($known);
        $this->runAlerts();
        $this->assertSame(['resolved', $me->user_email, ["{$known->id}:_silent"]], $this->sentMails()[1]);

        foreach ([15, 20, 25] as $minute) {
            $this->travel(5)->minutes();
            $this->reported($known);
            $this->runAlerts();
            $this->assertCount(2, $this->sentMails(), "+{$minute}");
        }

        $this->travel(5)->minutes();
        $this->reported($known);
        $this->runAlerts();
        $this->assertSame(['problem', $me->user_email, ["{$quiet->id}:_silent"]], $this->sentMails()[2]);
    }

    /**
     * @description The pause of the evaluation and its start, read from the cache: numbers stored
     *   as strings (Redis) count; a start in the future or a missing one starts now; the cache down
     *   = now (and the last run unknown).
     * @input Strings within 15 min; the last run 16 min ago; a start in the future; garbage; the
     *   cache throwing.
     * @output The stored start; now ×3; lastRun() of each; now / null.
     */
    public function test_the_watching_start(): void
    {
        $now = Carbon::parse('2026-12-01 12:00:00');
        $this->travelTo($now);
        $start = $now->copy()->subHour()->getTimestamp();

        Cache::put(ServerAlerts::LAST_RUN_KEY, (string) $now->copy()->subMinutes(5)->getTimestamp());
        Cache::put(ServerAlerts::WATCHING_KEY, (string) $start);
        $this->assertSame($start, ServerAlerts::watchingSince($now)->getTimestamp());
        $this->assertSame($now->getTimestamp(), ServerAlerts::lastRun()->getTimestamp());

        Cache::put(ServerAlerts::LAST_RUN_KEY, $now->copy()->subMinutes(16)->getTimestamp());
        $this->assertSame($now->getTimestamp(), ServerAlerts::watchingSince($now)->getTimestamp());

        Cache::put(ServerAlerts::WATCHING_KEY, $now->copy()->addMinute()->getTimestamp());
        $this->assertSame($now->getTimestamp(), ServerAlerts::watchingSince($now)->getTimestamp());

        Cache::put(ServerAlerts::LAST_RUN_KEY, 'x');
        Cache::put(ServerAlerts::WATCHING_KEY, '0');
        $this->assertNull(ServerAlerts::lastRun());
        $this->assertSame($now->getTimestamp(), ServerAlerts::watchingSince($now)->getTimestamp());

        Cache::shouldReceive('get')->andThrow(new \RuntimeException('redis down'));
        $this->assertSame($now->getTimestamp(), ServerAlerts::watchingSince($now)->getTimestamp());
        $this->assertNull(ServerAlerts::lastRun());
    }

    /**
     * @description Blocking or deleting a server closes its problems: the accounts told get one
     *   resolved e-mail naming both servers with the reason (the deleted one by its stored name);
     *   the rows go; the body tells why and the button opens the list.
     * @input me on; a and b failing; run; a blocked, b deleted; run.
     * @output problem; resolved [a:disk_space, b:database] with the notes, items without text,
     *   b removed; no rows; "Resolved on 2 servers"; the body names the reasons.
     */
    public function test_blocking_or_deleting_a_server_closes_its_problems(): void
    {
        $me = $this->optIn($this->sysadmin());
        $a = $this->server('aaaa');
        $this->reported($a, ['disk_space']);
        $b = $this->server('bbbb');
        $this->reported($b, ['database']);
        $this->runAlerts();

        $a->forceFill(['is_blocked' => true])->save();
        $bId = $b->id;
        $b->delete();
        $this->runAlerts();

        $this->assertSame(['resolved', $me->user_email, ["{$a->id}:disk_space", "{$bId}:database"]], $this->sentMails()[1]);
        $mail = $this->lastMail();
        $this->assertSame('The server was blocked - its reports are refused, it is not watched.', $mail->servers[0]['note']);
        $this->assertSame('The server was removed from JS Servery - it is not watched any more.', $mail->servers[1]['note']);
        $this->assertSame(['Klient bbbb', 'bbbb.cz', true], [$mail->servers[1]['name'], $mail->servers[1]['domain'], $mail->servers[1]['removed']]);
        $this->assertSame(['', ''], [$mail->servers[0]['items'][0]['text'], $mail->servers[1]['items'][0]['text']]);
        $this->assertSame(0, JsServersAlert::query()->count());
        $this->assertSame('[JS Servery] Resolved on 2 servers', $mail->envelope()->subject);

        config(['app.frontend_url' => 'https://admin.example.cz']);
        $html = $mail->render();
        $this->assertStringContainsString('The problems of 2 servers are gone.', $html);
        $this->assertStringContainsString('it is not watched any more.', $html);
        $this->assertStringContainsString('href="https://admin.example.cz/admin/js-servers/servers"', $html);
        $this->assertStringContainsString('Open JS Servery', $html);
    }

    /**
     * @description With nobody to tell, a problem is still recorded (so a sysadmin who switches the
     *   e-mails on later is told); a sysadmin who switches them on during a problem gets its problem
     *   e-mail (the others are not told twice); one who switches them off gets no resolved e-mail;
     *   a deleted server nobody knew about leaves no row.
     * @input Nobody on: a failing; run; a on: run; b on: run; a off; ok: run; everybody off: b
     *   fails, run, b deleted, run.
     * @output Nothing, open {disk_space: []}; problem to a; problem to b only; resolved to b only;
     *   no row of the deleted server, no e-mail.
     */
    public function test_switching_the_emails_on_or_off_during_a_problem(): void
    {
        $server = $this->server();
        $this->reported($server, ['disk_space']);
        $this->assertSame(0, $this->runAlerts());
        Mail::assertNothingSent();
        $this->assertSame([['disk_space' => []], []], $this->stateOf($server));

        $a = $this->optIn($this->sysadmin(['user_email' => 'a@example.com']));
        $this->runAlerts();
        $this->assertSame([['problem', 'a@example.com', ["{$server->id}:disk_space"]]], $this->sentMails());

        $b = $this->optIn($this->sysadmin(['user_email' => 'b@example.com']));
        $this->runAlerts();
        $this->assertSame(['problem', 'b@example.com', ["{$server->id}:disk_space"]], $this->sentMails()[1]);
        $this->assertCount(2, $this->sentMails());

        JsServersRecipient::query()->where('user_id', $a->id)->delete();
        $this->reported($server);
        $this->runAlerts();
        $this->assertSame(['resolved', 'b@example.com', ["{$server->id}:disk_space"]], $this->sentMails()[2]);
        $this->assertCount(3, $this->sentMails());
        $this->assertNull($this->stateOf($server));

        JsServersRecipient::query()->delete();
        $gone = $this->server('bbbb');
        $this->reported($gone, ['database']);
        $this->runAlerts();
        $goneId = $gone->id;
        $gone->delete();
        $this->runAlerts();
        $this->assertNull($this->stateOf($goneId));
        $this->assertCount(3, $this->sentMails());
        $this->assertNotContains($b->id, ServerAlerts::recipients()->pluck('id')->all());
    }

    // ── nothing lost ────────────────────────────────────────────────────────────

    /**
     * @description An e-mail that was not delivered is never marked as sent: the next run sends it
     *   again (problem and resolved alike) until it is delivered; pending() counts what waits.
     * @input Mail server down: failing; up: run; down: ok; up: run; run.
     * @output 1, nothing, pending 1; problem, 0, pending 0; 1, resolved waiting for me, pending 1;
     *   resolved, no row; nothing more.
     */
    public function test_an_undelivered_email_is_sent_again(): void
    {
        $me = $this->optIn($this->sysadmin());
        $server = $this->server();
        $down = true;
        $this->flakyMail(function () use (&$down) {
            return $down ? new TransportException('Connection could not be established.') : null;
        });

        $this->reported($server, ['disk_space']);
        $this->assertSame(1, $this->runAlerts());
        $this->assertSame([], self::$delivered);
        $this->assertSame([['disk_space' => []], []], $this->stateOf($server));
        $this->assertSame(1, ServerAlerts::pending());

        $down = false;
        $this->assertSame(0, $this->runAlerts());
        $this->assertSame([['problem', $me->user_email, ["{$server->id}:disk_space"]]], self::$delivered);
        $this->assertSame(0, ServerAlerts::pending());

        $down = true;
        $this->reported($server);
        $this->assertSame(1, $this->runAlerts());
        $this->assertSame([[], ['disk_space' => [$me->id]]], $this->stateOf($server));
        $this->assertSame(1, ServerAlerts::pending());

        $down = false;
        $this->assertSame(0, $this->runAlerts());
        $this->assertSame(['resolved', $me->user_email, ["{$server->id}:disk_space"]], self::$delivered[1]);
        $this->assertNull($this->stateOf($server));
        $this->runAlerts();
        $this->assertCount(2, self::$delivered);
    }

    /**
     * @description A mail server that does not answer stops the sending of the run after the first
     *   attempt - all wait for the next run; an error of one e-mail (not of the server) does not
     *   stop the others. Each logged with the class only.
     * @input Two recipients; the server down; then the e-mail to a fails by itself; then up.
     * @output One attempt, 2 undelivered, one log line; b delivered, a waits (1), one log line; a
     *   delivered.
     */
    public function test_a_mail_server_outage_stops_the_sending_of_the_run(): void
    {
        $a = $this->optIn($this->sysadmin(['user_email' => 'a@example.com']));
        $b = $this->optIn($this->sysadmin(['user_email' => 'b@example.com']));
        $server = $this->server();
        $this->reported($server, ['disk_space']);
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
        Log::shouldReceive('warning')->once()->with('JS Servery e-mails were not sent - the mail server does not answer (Symfony\Component\Mailer\Exception\TransportException); the next run tries again.');
        Log::shouldReceive('warning')->once()->with('JS Servery e-mail was not sent (RuntimeException); the next run tries again.');

        $this->assertSame(2, $this->runAlerts());
        $this->assertSame(1, $attempts);

        $mode = 'a';
        $this->assertSame(1, $this->runAlerts());
        $this->assertSame([['problem', 'b@example.com', ["{$server->id}:disk_space"]]], self::$delivered);
        $this->assertSame([['disk_space' => [$b->id]], []], $this->stateOf($server));

        $mode = 'up';
        $this->assertSame(0, $this->runAlerts());
        $this->assertSame([['disk_space' => [$a->id, $b->id]], []], $this->stateOf($server));
    }

    /**
     * @description A problem back before its resolved e-mail was delivered (and still within the
     *   cooldown) is held: the resolved e-mail waits while it fails and goes out once it works.
     * @input Problem told; mail down: ok; mail up: failing again; run; ok; run.
     * @output Resolved waiting; nothing delivered while failing (still waiting); then resolved.
     */
    public function test_a_problem_back_before_its_resolved_email_is_held(): void
    {
        $me = $this->optIn($this->sysadmin());
        $server = $this->server();
        $down = false;
        $this->flakyMail(function () use (&$down) {
            return $down ? new TransportException('timeout') : null;
        });
        $this->reported($server, ['disk_space']);
        $this->runAlerts();

        $down = true;
        $this->reported($server);
        $this->runAlerts();
        $this->assertSame([[], ['disk_space' => [$me->id]]], $this->stateOf($server));

        $down = false;
        $this->reported($server, ['disk_space']);
        $this->runAlerts();
        $this->runAlerts();
        $this->assertCount(1, self::$delivered);
        $this->assertSame([[], ['disk_space' => [$me->id]]], $this->stateOf($server));
        $this->assertSame(1, ServerAlerts::pending());

        $this->reported($server);
        $this->runAlerts();
        $this->assertSame(['resolved', $me->user_email, ["{$server->id}:disk_space"]], self::$delivered[1]);
        $this->assertNull($this->stateOf($server));
    }

    /**
     * @description A server that keeps switching gets no second problem e-mail within the cooldown
     *   (60 minutes) - it goes out after it; a problem back after the cooldown while its resolved
     *   e-mail still waits is open again for the accounts that know it (no second problem e-mail).
     * @input Failing, ok, failing (cooldown), 61 minutes later; then mail down: ok, 61 min later
     *   failing again with mail up.
     * @output problem, resolved, -, problem; then nothing new: open again for me.
     */
    public function test_the_cooldown(): void
    {
        $me = $this->optIn($this->sysadmin());
        $server = $this->server();
        $this->reported($server, ['disk_space']);
        $this->runAlerts();
        $this->reported($server);
        $this->runAlerts();
        $this->reported($server, ['disk_space']);
        $this->runAlerts();
        $this->assertSame(['problem', 'resolved'], array_column($this->sentMails(), 0));
        $this->assertNull($this->stateOf($server));

        $this->travel(61)->minutes();
        $this->runAlerts();
        $this->assertSame(['problem', 'resolved', 'problem'], array_column($this->sentMails(), 0));

        $down = true;
        $this->flakyMail(function () use (&$down) {
            return $down ? new TransportException('timeout') : null;
        });
        $this->reported($server);
        $this->runAlerts();
        $this->assertSame([[], ['disk_space' => [$me->id]]], $this->stateOf($server));

        $this->travel(61)->minutes();
        $down = false;
        $this->reported($server, ['disk_space']);
        $this->runAlerts();
        $this->assertSame([], self::$delivered);
        $this->assertSame([['disk_space' => [$me->id]], []], $this->stateOf($server));
    }

    /**
     * @description The cache down: no lock, no cooldown, no watching - the problem e-mail of a
     *   failing check still goes out (a new silent problem waits).
     * @input Every cache call throws; a failing server and a silent one; me on.
     * @output One problem e-mail [failing:disk_space].
     */
    public function test_a_cache_outage_does_not_silence_the_email(): void
    {
        $me = $this->optIn($this->sysadmin());
        $server = $this->server('aaaa');
        $this->reported($server, ['disk_space']);
        $this->reported($this->server('bbbb'), [], now()->subHour());
        Cache::shouldReceive('lock')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('add')->andThrow(new \RuntimeException('redis down'));

        $this->assertSame(0, $this->runAlerts());

        $this->assertSame([['problem', $me->user_email, ["{$server->id}:disk_space"]]], $this->sentMails());
    }

    /**
     * @description One run at a time: a held lock = nothing (null, the command says so); a lock
     *   that cannot be released does not break the run.
     * @input The lock taken by another run; then a lock whose release() throws.
     * @output null + "Another evaluation is running."; then 0 + "Undelivered e-mails: 0".
     */
    public function test_one_run_at_a_time(): void
    {
        $held = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $held->shouldReceive('get')->twice()->andReturn(false);
        $held->shouldNotReceive('release');
        $broken = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $broken->shouldReceive('get')->once()->andReturn(true);
        $broken->shouldReceive('release')->once()->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('lock')->times(3)->andReturn($held, $held, $broken);
        Cache::shouldReceive('get')->andReturn(null);
        Cache::shouldReceive('put')->andReturn(true);

        $this->assertNull($this->runAlerts());
        $this->artisan('js-servers:alerts')->expectsOutput('Another evaluation is running.')->assertExitCode(0);
        $this->assertSame(0, $this->runAlerts());
    }

    /**
     * @description Recipients that cannot be read do not break the run: nothing is marked as sent
     *   (1 undelivered, one log line) and the next run tells.
     * @input A failing server; the recipients table missing; then back.
     * @output 1, a log line, open {disk_space: []}; then the problem e-mail.
     */
    public function test_unreadable_recipients_do_not_break_the_run(): void
    {
        $me = $this->optIn($this->sysadmin());
        $server = $this->server();
        $this->reported($server, ['disk_space']);
        Schema::rename('js_servers_recipients', 'js_servers_recipients_off');
        Log::shouldReceive('stack')->once()->andReturnSelf();
        Log::shouldReceive('warning')->once()->with(\Mockery::pattern('/^JS Servery e-mail: the recipients cannot be read \(.+\)\.$/'));

        $this->assertSame(1, $this->runAlerts());
        $this->assertSame([['disk_space' => []], []], $this->stateOf($server));

        Schema::rename('js_servers_recipients_off', 'js_servers_recipients');
        $this->runAlerts();
        $this->assertSame([['problem', $me->user_email, ["{$server->id}:disk_space"]]], $this->sentMails());
    }

    /**
     * @description The stored state is read defensively: keys that are neither checks nor the
     *   silent problem, ids that are not whole numbers above 0 and values that are not lists are
     *   dropped; a missing row is empty.
     * @input open {disk_space: [3, '4', 'x', 0, 3], 'Bad Key': [1], '_silent': 'x'}, resolved 'x'.
     * @output open {disk_space: [3, 4], _silent: []}, resolved []; null row = empty.
     */
    public function test_the_state_is_read_defensively(): void
    {
        $alert = new JsServersAlert(['open' => ['disk_space' => [3, '4', 'x', 0, 3], 'Bad Key' => [1], '_silent' => 'x'], 'resolved' => 'x']);

        $this->assertSame(['open' => ['disk_space' => [3, 4], '_silent' => []], 'resolved' => []], ServerAlerts::state($alert));
        $this->assertSame(['open' => [], 'resolved' => []], ServerAlerts::state(null));
    }

    // ── the e-mail ──────────────────────────────────────────────────────────────

    /**
     * @description The content of a problem e-mail about one server: the red notice, the server, its
     *   lines (a check without a stored result = "Fails in the last report.", a silent server
     *   without a time = "No report."), the button to the server, how to stop them; no key or
     *   secret of the server.
     * @input A problem mail built by hand; frontend https://admin.example.cz.
     * @output The texts and the link /admin/js-servers/servers/7; the preheader; "Open the server".
     */
    public function test_the_content_of_the_email(): void
    {
        config(['app.frontend_url' => 'https://admin.example.cz/']);
        $mail = new ServerAlertMail(ServerAlertMail::PROBLEM, [[
            'id' => 7, 'name' => 'Pekárna Novák', 'domain' => 'pekarna.cz', 'removed' => false, 'note' => null,
            'items' => [['key' => 'queue_worker', 'label' => 'Queue worker', 'text' => 'Fails in the last report.']],
        ]]);

        $this->assertSame('[JS Servery] New problem: Pekárna Novák', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringContainsString('A server of a client has a problem.', $html);
        $this->assertStringContainsString('Pekárna Novák', $html);
        $this->assertStringContainsString('(pekarna.cz)', $html);
        $this->assertStringContainsString('<strong style="color:#222222;">Queue worker</strong> - Fails in the last report.', $html);
        $this->assertStringContainsString('href="https://admin.example.cz/admin/js-servers/servers/7"', $html);
        $this->assertStringContainsString('Open the server', $html);
        $this->assertStringContainsString('JS Servery → Nastavení', $html);
        $this->assertStringContainsString('A problem: Pekárna Novák', $html);

        $resolved = new ServerAlertMail(ServerAlertMail::RESOLVED, [[
            'id' => 7, 'name' => 'Pekárna Novák', 'domain' => 'pekarna.cz', 'removed' => false, 'note' => null,
            'items' => [['key' => '_silent', 'label' => 'Silent', 'text' => 'Reports again.']],
        ]]);
        $this->assertSame('[JS Servery] Resolved: Pekárna Novák', $resolved->envelope()->subject);
        $this->assertStringContainsString('The problem of a server is gone.', $resolved->render());
        $this->assertSame(['7:_silent'], $resolved->keys());

        $many = new ServerAlertMail(ServerAlertMail::PROBLEM, [
            ['id' => 1, 'name' => 'A', 'domain' => 'a.cz', 'removed' => false, 'note' => null, 'items' => []],
            ['id' => 2, 'name' => 'B', 'domain' => 'b.cz', 'removed' => false, 'note' => null, 'items' => []],
        ]);
        $this->assertStringContainsString('2 servers of clients have a problem.', $many->render());
    }

    /**
     * @description The line of a failing check whose result in the last report has no code (and a
     *   value of the list that is not a check) - built by the evaluation.
     * @input A failing server whose last report holds [{disk_space, fail} without a code, 'junk'].
     * @output "Fails in the last report." for the check.
     */
    public function test_a_check_without_its_result(): void
    {
        $this->optIn($this->sysadmin());
        $server = $this->server();
        $this->reported($server, ['disk_space']);
        $report = JsServersReport::query()->first();
        $report->checks = [['key' => 'disk_space', 'status' => 'fail'], 'junk'];
        $report->save();

        $this->runAlerts();

        $this->assertSame('Fails in the last report.', $this->lastMail()->servers[0]['items'][0]['text']);
    }

    // ── command, schedule, badge, migration ─────────────────────────────────────

    /**
     * @description The command runs the evaluation and prints what is left undelivered; the
     *   scheduler runs it every 5 minutes in the background (and the pruning hourly).
     * @input A failing server, me on; `js-servers:alerts`; the schedule.
     * @output "Undelivered e-mails: 0" + the e-mail; js-servers:alerts '*\/5 * * * *' in the
     *   background; js-servers:prune hourly.
     */
    public function test_the_command_and_the_schedule(): void
    {
        $this->optIn($this->sysadmin());
        $this->reported($this->server(), ['disk_space']);

        $this->artisan('js-servers:alerts')->expectsOutput('Undelivered e-mails: 0')->assertExitCode(0);
        $this->assertCount(1, $this->sentMails());

        $events = collect(app(Schedule::class)->events());
        $alerts = $events->first(fn ($event) => str_contains((string) $event->command, 'js-servers:alerts'));
        $this->assertNotNull($alerts);
        $this->assertSame('*/5 * * * *', $alerts->expression);
        $this->assertTrue($alerts->runInBackground);
        $this->assertSame('0 * * * *', $events->first(fn ($event) => str_contains((string) $event->command, 'js-servers:prune'))->expression);
    }

    /**
     * @description The badge of JS Servery: the servers with a problem (failing, silent, warning,
     *   never reported) as an attention kind at Servery - for the sysadmin only; registered for the
     *   core notifications and in the answer of `core/notifications` of a sysadmin.
     * @input Servers: fail, silent, warn, never, ok, blocked; the context of a sysadmin and of an
     *   account with every permission; GET /api/core/notifications as a sysadmin.
     * @output count 4, attention, link /admin/js-servers/servers; nothing for the other account;
     *   the kind in the answer.
     */
    public function test_the_badge(): void
    {
        $this->reported($this->server('aaaa'), ['disk_space']);
        $this->reported($this->server('bbbb'), [], now()->subHour());
        $this->reported($this->server('cccc'), [], null, ['cache']);
        $this->server('dddd');
        $this->reported($this->server('eeee'));
        $this->reported($this->server('ffff', ['is_blocked' => true]), ['disk_space']);

        $kinds = (new JsServersNotificationSource())->kinds(new NotificationContext('js-servers', 'view-js-servers', null, [], now()));
        $this->assertSame([['kind' => 'js_servers_problems', 'module' => 'js-servers', 'link' => '/admin/js-servers/servers', 'count' => 4, 'attention' => true]], $kinds);
        $this->assertSame([], (new JsServersNotificationSource())->kinds(new NotificationContext('js-servers', 'view-js-servers', ['view-js-servers', 'sysadmin'], [], now())));
        $this->assertContains(JsServersNotificationSource::class, array_map(fn (array $pair) => get_class($pair[1]), AppRegistry::notificationSources()));

        $this->signIn($this->sysadmin());
        $answer = collect($this->getJson('/api/core/notifications')->assertOk()->json('data.kinds'))->keyBy('kind');
        $this->assertSame(4, $answer['js_servers_problems']['count']);
    }

    /**
     * @description The migration creates both tables (and does nothing when they exist; the
     *   recipients with the foreign key to users), down() removes them again; a recipients table
     *   left without its foreign key (the first version failed on MySQL) is made again.
     * @input The test tables dropped; up(); up() again; down(); down() again; a recipients table
     *   without the key; up().
     * @output Tables with their columns and the key; no error; tables gone; the key there.
     */
    public function test_the_migration(): void
    {
        Schema::drop('js_servers_alerts');
        Schema::drop('js_servers_recipients');
        $migration = require base_path('app/Apps/JsServers/Database/Migrations/2026_12_01_000003_create_js_servers_alerts.php');

        $migration->up();
        $this->assertTrue(Schema::hasColumns('js_servers_recipients', ['id', 'user_id', 'created_at']));
        $this->assertTrue(Schema::hasColumns('js_servers_alerts', ['id', 'server_id', 'name', 'domain', 'open', 'resolved', 'created_at', 'updated_at']));
        $migration->up();

        $this->assertSame(['user_id'], Schema::getForeignKeys('js_servers_recipients')[0]['columns']);
        $this->assertSame('users', Schema::getForeignKeys('js_servers_recipients')[0]['foreign_table']);

        $migration->down();
        $this->assertFalse(Schema::hasTable('js_servers_alerts'));
        $this->assertFalse(Schema::hasTable('js_servers_recipients'));
        $migration->down();

        // the table left by the first version (MySQL made it, its foreign key failed): made again
        Schema::create('js_servers_recipients', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->timestamp('created_at')->nullable();
        });
        $migration->up();
        $this->assertCount(1, Schema::getForeignKeys('js_servers_recipients'));
        $this->assertTrue(Schema::hasTable('js_servers_alerts'));
    }
}
