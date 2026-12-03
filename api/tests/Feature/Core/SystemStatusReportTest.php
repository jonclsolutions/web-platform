<?php

/**
 * @file SystemStatusReportTest.php
 * @path api/tests/Feature/Core/SystemStatusReportTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The report of every run of the system status to the central installation
 *   (StatusReporter) and its check (ReportCheck): off without the setting; the signed request (id,
 *   timestamp, nonce, HMAC over the exact body, no redirect); what the body holds and what it never
 *   holds (secrets of the configuration, addresses, e-mails); a wrong setting sends nothing; a
 *   refused or failed delivery is logged and never breaks the run; the stored run tells whether its
 *   own report got through.
 * @dependencies Tests\TestCase (SQLite schema, accounts).
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\Checks\ReportCheck;
use App\Support\SystemStatus\StatusReporter;
use App\Support\SystemStatus\SystemCheck;
use App\Support\SystemStatus\SystemHeartbeat;
use App\Support\SystemStatus\SystemStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * @description A check with values the report may carry (key `fake_disk`).
 */
final class ReportedSystemCheck implements SystemCheck
{
    public function key(): string
    {
        return 'fake_disk';
    }

    public function run(): CheckResult
    {
        return CheckResult::warn('low', ['free_percent' => 9.5, 'driver' => 'mysql']);
    }
}

class SystemStatusReportTest extends TestCase
{
    /** @description The setting of a valid report. */
    private const SETTING = [
        'url' => 'https://central.example.com/api/js-servers/report',
        'id'  => 'srv_0123456789abcdef01234567',
        'key' => '6f1c1b7e0f4d4c3a9b8e7d6c5b4a39281706f5e4d3c2b1a09f8e7d6c5b4a3928',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['system_status.checks' => [ReportedSystemCheck::class, ReportCheck::class]]);
    }

    /**
     * @description Sets the report up.
     * @param array<string, string> $overrides Settings to change.
     * @return void
     */
    private function setUpReport(array $overrides = []): void
    {
        config(['system_status.report' => array_merge(self::SETTING, ['timeout_seconds' => 5], $overrides)]);
    }

    /**
     * @description The result of the report check stored in a run.
     * @param CoreSystemCheck $run The run.
     * @return array<string, mixed>
     */
    private function reportOf(CoreSystemCheck $run): array
    {
        return collect($run->fresh()->checks)->firstWhere('key', 'report');
    }

    /**
     * @description Without the setting nothing is sent and the check does not apply.
     * @input STATUS_REPORT_* empty; a run.
     * @output No request; report skip / not_configured; run status warn (the fake check).
     */
    public function test_off_without_the_setting(): void
    {
        Http::fake();
        config(['system_status.report' => ['url' => '', 'id' => '', 'key' => '', 'timeout_seconds' => 5]]);

        $run = app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_SCHEDULE);

        Http::assertNothingSent();
        $this->assertSame(['skip', 'not_configured'], [$this->reportOf($run)['status'], $this->reportOf($run)['code']]);
        $this->assertFalse(StatusReporter::configured());
    }

    /**
     * @description The signed report: POST to the address with the id, a timestamp of now, a
     *   32-hex nonce and `sha256=` HMAC over "<timestamp>\n<nonce>\n<body>" with the key (checked
     *   against the exact body); JSON; the body in format 1 with the version, the environment, the
     *   run and its checks (states, codes, safe values only) without the check `report` itself; the
     *   delivery noted and the stored run tells it (report ok, 0 min).
     * @input Report set up; app.version 2026.12.1; the central answers 202; a scheduled run.
     * @output One request as described; report ok {minutes 0}; beat `report` written.
     */
    public function test_the_signed_report(): void
    {
        config(['app.version' => '2026.12.1']);
        $this->setUpReport();
        Http::fake(['central.example.com/*' => Http::response(['data' => 'ok'], 202)]);

        $run = app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_SCHEDULE);

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request) use ($run) {
            $body = $request->body();
            $timestamp = $request->header('X-Report-Timestamp')[0];
            $nonce = $request->header('X-Report-Nonce')[0];
            $data = json_decode($body, true);

            $this->assertSame('POST', $request->method());
            $this->assertSame(self::SETTING['url'], $request->url());
            $this->assertSame('application/json', $request->header('Content-Type')[0]);
            $this->assertSame(self::SETTING['id'], $request->header('X-Report-Id')[0]);
            $this->assertEqualsWithDelta(now()->getTimestamp(), (int) $timestamp, 5); // the clock of the test
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $nonce);
            $this->assertSame('sha256=' . hash_hmac('sha256', "{$timestamp}\n{$nonce}\n{$body}", self::SETTING['key']), $request->header('X-Report-Signature')[0]);
            $this->assertSame(1, $data['format']);
            $this->assertSame(self::SETTING['id'], $data['report_id']);
            $this->assertSame(['version' => '2026.12.1', 'environment' => 'testing'], $data['installation']);
            $this->assertSame([$run->id, 'warn', 'schedule'], [$data['run']['id'], $data['run']['status'], $data['run']['trigger']]);
            $this->assertSame(['key' => 'fake_disk', 'status' => 'warn', 'code' => 'low', 'values' => ['free_percent' => 9.5, 'driver' => 'mysql']], $data['run']['checks'][0]);
            // the check of the report itself stays at home (its arrival proves it)
            $this->assertNotContains('report', array_column($data['run']['checks'], 'key'));

            return true;
        });
        $this->assertSame(['ok', 'ok', ['minutes' => 0]], [$this->reportOf($run)['status'], $this->reportOf($run)['code'], $this->reportOf($run)['values']]);
        $this->assertSame(0, SystemHeartbeat::ageMinutes(StatusReporter::BEAT));
    }

    /**
     * @description The check of the report itself is never sent and the state of the run follows
     *   the checks sent: a run that warns only because its report was not delivered yet (the very
     *   first one) is ok at the central installation; a value of the list that is not a check is
     *   dropped; a run with no other check keeps its own state.
     * @input A run warn: database ok + report warn (never_delivered) + 'junk'; a run warn with
     *   the report check only.
     * @output checks [database], status ok; checks [], status warn.
     */
    public function test_the_report_check_stays_at_home(): void
    {
        $this->setUpReport();
        $run = CoreSystemCheck::create(['status' => 'warn', 'trigger' => 'schedule', 'duration_ms' => 3, 'checks' => [
            ['key' => 'database', 'status' => 'ok', 'code' => 'ok', 'values' => ['ms' => 4]],
            ['key' => 'report', 'status' => 'warn', 'code' => 'never_delivered', 'values' => []],
            'junk',
        ]]);

        $payload = StatusReporter::payload($run);
        $this->assertSame(['database'], array_column($payload['run']['checks'], 'key'));
        $this->assertSame('ok', $payload['run']['status']);

        $alone = CoreSystemCheck::create(['status' => 'warn', 'trigger' => 'schedule', 'duration_ms' => 3, 'checks' => [
            ['key' => 'report', 'status' => 'warn', 'code' => 'never_delivered', 'values' => []],
        ]]);
        $payload = StatusReporter::payload($alone);
        $this->assertSame([[], 'warn'], [$payload['run']['checks'], $payload['run']['status']]);
    }

    /**
     * @description The report never carries a secret or an address: the key, APP_KEY, the
     *   password of the database and of the mail, the address of the central installation, an
     *   e-mail - even when a check returns them as values (CheckResult::values() drops them).
     * @input Secrets in the configuration; a stored run whose check values hold a path, an e-mail,
     *   a URL and a long text; payload() of it.
     * @output None of them in the JSON body.
     */
    public function test_the_report_holds_no_secret(): void
    {
        $this->setUpReport();
        config(['app.key' => 'base64:SECRET-APP-KEY-VALUE', 'database.connections.mysql.password' => 'SECRET-DB-PASSWORD', 'mail.mailers.smtp.password' => 'SECRET-MAIL']);
        $run = CoreSystemCheck::create(['status' => 'fail', 'trigger' => 'manual', 'duration_ms' => 3, 'checks' => [
            ['key' => 'x', 'status' => 'fail', 'code' => 'odd', 'values' => ['path' => '/srv/app/.env', 'mail' => 'sysadmin@example.com', 'url' => 'https://central.example.com', 'text' => 'mysql://root:SECRET-DB-PASSWORD@db']],
            ['key' => '../evil key', 'status' => 'weird', 'code' => 'a b', 'values' => []],
        ]]);

        $body = json_encode(StatusReporter::payload($run));

        foreach ([self::SETTING['key'], 'SECRET-APP-KEY-VALUE', 'SECRET-DB-PASSWORD', 'SECRET-MAIL', 'central.example.com', '/srv/app', 'sysadmin@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, $secret);
        }
        $this->assertSame(['key' => 'unknown', 'status' => 'fail', 'code' => 'unknown', 'values' => []], json_decode($body, true)['run']['checks'][1]);
    }

    /**
     * @description A wrong setting sends nothing and the check says why: one of the three
     *   missing, plain HTTP to another host, a login in the address, an invalid id, an invalid key;
     *   plain HTTP to this machine or a container name is allowed.
     * @input Settings: no key; http://central.example.com; https://u:p@central.example.com; id
     *   'abc'; key 'short'; then http://localhost:8000, http://127.0.0.1, http://[::1]:8080,
     *   http://app:8000.
     * @output warn misconfigured {problem missing | not_https ×2 | invalid_id | invalid_key}, no
     *   request, a log line each; the local addresses are valid (problem null).
     */
    public function test_a_wrong_setting_sends_nothing(): void
    {
        Http::fake();
        Log::shouldReceive('stack')->andReturnSelf();
        Log::shouldReceive('warning')->times(5);
        foreach ([
            [['key' => ''], 'missing'],
            [['url' => 'http://central.example.com/api/js-servers/report'], 'not_https'],
            [['url' => 'https://u:p@central.example.com/api/js-servers/report'], 'not_https'],
            [['id' => 'abc'], 'invalid_id'],
            [['key' => 'short'], 'invalid_key'],
        ] as [$overrides, $problem]) {
            $this->setUpReport($overrides);
            $run = app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_SCHEDULE);
            $this->assertSame(['warn', 'misconfigured', ['problem' => $problem]], [$this->reportOf($run)['status'], $this->reportOf($run)['code'], $this->reportOf($run)['values']], $problem);
        }
        Http::assertNothingSent();

        foreach (['http://localhost:8000/r', 'http://127.0.0.1/r', 'http://[::1]:8080/r', 'http://app:8000/r'] as $url) {
            $this->setUpReport(['url' => $url]);
            $this->assertNull(StatusReporter::problem(), $url);
        }
    }

    /**
     * @description A refused or failed delivery never breaks the run: logged with the HTTP status
     *   or the class of the error only; not noted as delivered (report warn never, later
     *   not_delivered with the age); a redirect is not followed (the signed body goes nowhere else).
     * @input The central answers 401; then a connection error; then a 302 to another host; then a
     *   delivery and 31 minutes later a 500.
     * @output 3 runs stored, warn never ×3, 3 log lines, the redirect target never asked; then ok;
     *   then warn not_delivered {minutes 31}.
     */
    public function test_a_failed_delivery_never_breaks_the_run(): void
    {
        $this->setUpReport();
        Log::shouldReceive('stack')->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('System status report not accepted (HTTP 401).');
        Log::shouldReceive('warning')->once()->with('System status report not delivered (Illuminate\Http\Client\ConnectionException).');
        Log::shouldReceive('warning')->once()->with('System status report not accepted (HTTP 302).');
        Log::shouldReceive('warning')->once()->with('System status report not accepted (HTTP 500).');
        Http::fakeSequence('central.example.com/*')
            ->push('', 401)
            ->pushFailedConnection()
            ->push('', 302, ['Location' => 'https://elsewhere.example.org/steal'])
            ->push('', 200)
            ->push('', 500);

        for ($i = 0; $i < 3; $i++) {
            $run = app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_SCHEDULE);
            $this->assertSame(['warn', 'never'], [$this->reportOf($run)['status'], $this->reportOf($run)['code']]);
        }
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), 'elsewhere'));

        $this->assertSame('ok', $this->reportOf(app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_MANUAL))['status']);
        $this->travel(31)->minutes();
        $run = app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_WATCHDOG);
        $this->assertSame(['warn', 'not_delivered', ['minutes' => 31]], [$this->reportOf($run)['status'], $this->reportOf($run)['code'], $this->reportOf($run)['values']]);
        $this->assertSame(5, CoreSystemCheck::count());
    }

    /**
     * @description The check never crashes: the table of the beats unreadable = no delivery known.
     * @input Report set up; the table core_system_heartbeats dropped; ReportCheck::run().
     * @output warn never.
     */
    public function test_the_check_without_its_table(): void
    {
        $this->setUpReport();
        \Illuminate\Support\Facades\Schema::drop('core_system_heartbeats');

        $result = (new ReportCheck())->run();

        $this->assertSame(['warn', 'never'], [$result->status, $result->code]);
    }

    /**
     * @description The texts of the e-mail know the check and its results.
     * @input label('report'); describe of ok, misconfigured, not_delivered.
     * @output The English sentences.
     */
    public function test_the_texts(): void
    {
        $this->assertSame('Report to the central server', \App\Support\SystemStatus\SystemStatusTexts::label('report'));
        $this->assertSame('Delivered 3 min ago.', \App\Support\SystemStatus\SystemStatusTexts::describe(['key' => 'report', 'code' => 'ok', 'values' => ['minutes' => 3]]));
        $this->assertSame('The setting is not valid (invalid_key) - nothing is sent.', \App\Support\SystemStatus\SystemStatusTexts::describe(['key' => 'report', 'code' => 'misconfigured', 'values' => ['problem' => 'invalid_key']]));
        $this->assertSame('Last delivered 40 min ago.', \App\Support\SystemStatus\SystemStatusTexts::describe(['key' => 'report', 'code' => 'not_delivered', 'values' => ['minutes' => 40]]));
    }
}
