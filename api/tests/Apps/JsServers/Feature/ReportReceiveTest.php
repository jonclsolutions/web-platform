<?php

/**
 * @file ReportReceiveTest.php
 * @path api/tests/Apps/JsServers/Feature/ReportReceiveTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The endpoint receiving the reports of the servers (POST /api/js-servers/report,
 *   ReportController / ReportReceiver): a valid signed report is stored and updates its server;
 *   the core sender reaches it end to end; everything else is refused before anything is stored -
 *   headers, time, unknown / blocked server, signature, tampered body (401, the same answer), the
 *   body format (422), a replay (409), size (413), too many (429); the answers and the server log
 *   never carry the body, the key or the signature; old reports are pruned; deleting a server
 *   deletes its reports.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\JsServers\Feature;

use App\Apps\JsServers\Models\JsServersReport;
use App\Apps\JsServers\Models\JsServersServer;
use App\Apps\JsServers\Support\ReportReceiver;
use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\StatusReporter;
use App\Support\SystemStatus\SystemCheck;
use App\Support\SystemStatus\SystemStatus;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * @description A failing check of the sending installation in the end-to-end test.
 */
final class FailingDiskCheck implements SystemCheck
{
    public function key(): string
    {
        return 'disk_space';
    }

    public function run(): CheckResult
    {
        return CheckResult::fail('critical', ['free_percent' => 3.2, 'free_gb' => 1.1]);
    }
}

/**
 * @description POST /api/js-servers/report.
 */
class ReportReceiveTest extends TestCase
{
    /** @var JsServersServer The registered server of the tests. */
    private JsServersServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
        $this->server = $this->registered('srv_0123456789abcdef01234567', str_repeat('ab', 32));
    }

    /**
     * @description Registers a server with the given id and key.
     * @param string $id Public id.
     * @param string $key Key (64 hex).
     * @param array<string, mixed> $attributes Other columns.
     * @return JsServersServer
     */
    private function registered(string $id, string $key, array $attributes = []): JsServersServer
    {
        $server = new JsServersServer(['name' => 'Klient ' . substr($id, -4), 'domain' => substr($id, -6) . '.cz']);
        $server->forceFill(['report_id' => $id, 'secret' => $key] + $attributes)->save();

        return $server;
    }

    /**
     * @description A valid body of format 1 for the test server.
     * @param array<string, mixed> $overrides Top level keys to replace.
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return array_replace([
            'format'       => 1,
            'report_id'    => $this->server->report_id,
            'sent_at'      => now()->toIso8601ZuluString(),
            'installation' => ['version' => '2026.12.1', 'environment' => 'production'],
            'run'          => [
                'id' => 42, 'status' => 'warn', 'trigger' => 'schedule', 'created_at' => now()->toIso8601ZuluString(), 'duration_ms' => 380,
                'checks' => [
                    ['key' => 'database', 'status' => 'ok', 'code' => 'ok', 'values' => ['ms' => 4, 'driver' => 'mysql']],
                    ['key' => 'disk_space', 'status' => 'warn', 'code' => 'low', 'values' => ['free_percent' => 11.3, 'path' => '/srv/app', 'free_gb' => 8.7]],
                ],
            ],
        ], $overrides);
    }

    /**
     * @description Sends a report signed with the key (or any headers given).
     * @param string|array<string, mixed> $body Body (an array is JSON-encoded).
     * @param array<string, string|null> $headers Header overrides (null = left out).
     * @param string|null $key Key of the signature (default the test server's).
     * @param string|null $signedBody Body the signature covers (default the sent one).
     * @return TestResponse
     */
    private function send(string|array $body = [], array $headers = [], ?string $key = null, ?string $signedBody = null): TestResponse
    {
        $raw = is_array($body) ? json_encode($this->body($body), JSON_UNESCAPED_SLASHES) : $body;
        $timestamp = (string) ($headers['X-Report-Timestamp'] ?? now()->getTimestamp());
        $nonce = (string) ($headers['X-Report-Nonce'] ?? bin2hex(random_bytes(16)));
        $all = array_replace([
            'X-Report-Id'        => $this->server->report_id,
            'X-Report-Timestamp' => $timestamp,
            'X-Report-Nonce'     => $nonce,
            'X-Report-Signature' => 'sha256=' . StatusReporter::sign($key ?? str_repeat('ab', 32), $timestamp, $nonce, $signedBody ?? $raw),
        ], $headers);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($all as $name => $value) {
            if ($value !== null) {
                $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }

        return $this->call('POST', '/api/js-servers/report', [], [], [], $server, $raw);
    }

    /**
     * @description A valid report: 202, stored with its run, the installation, the checks (unsafe
     *   values dropped) and the counts; its server shows the last report.
     * @input The default body (database ok, disk warn with a path value).
     * @output 202 {accepted}; one report: warn, schedule, run 42, 380 ms, 2026.12.1 / production,
     *   disk values without the path, 0 failed / 1 warning; the server: last_status warn, version,
     *   counts, last_report_at now.
     */
    public function test_a_valid_report_is_stored(): void
    {
        $this->send()->assertStatus(202)->assertExactJson(['data' => ['accepted' => true]]);

        $report = JsServersReport::sole();
        $this->assertSame([$this->server->id, 'warn', 'schedule', 42, 380, '2026.12.1', 'production', 0, 1],
            [$report->server_id, $report->status, $report->trigger, $report->run_id, $report->duration_ms, $report->version, $report->environment, $report->failed, $report->warnings]);
        $this->assertSame(['free_percent' => 11.3, 'free_gb' => 8.7], $report->checks[1]['values']);
        $this->assertNotNull($report->run_at);
        $server = $this->server->fresh();
        $this->assertSame(['warn', '2026.12.1', 0, 1], [$server->last_status, $server->last_version, $server->last_failed, $server->last_warnings]);
        $this->assertNotNull($server->last_report_at);
    }

    /**
     * @description End to end: the sender of the core (StatusReporter, a real run of the system
     *   status) reaches this endpoint - its request is handed to the application unchanged.
     * @input The installation reports to https://central.test/api/js-servers/report with the id
     *   and key of the test server; a run with a failing disk check.
     * @output The sender got 202 (report check ok); one report fail, 1 failed, trigger manual;
     *   the server last_status fail.
     */
    public function test_the_core_sender_reaches_it(): void
    {
        config([
            'system_status.checks' => [FailingDiskCheck::class, \App\Support\SystemStatus\Checks\ReportCheck::class],
            'system_status.report' => ['url' => 'https://central.test/api/js-servers/report', 'id' => $this->server->report_id, 'key' => str_repeat('ab', 32), 'timeout_seconds' => 5],
        ]);
        Http::fake(function (ClientRequest $request) {
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach (['X-Report-Id', 'X-Report-Timestamp', 'X-Report-Nonce', 'X-Report-Signature'] as $name) {
                $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $request->header($name)[0];
            }
            $response = $this->call('POST', parse_url($request->url(), PHP_URL_PATH), [], [], [], $server, $request->body());

            return Http::response($response->getContent(), $response->getStatusCode());
        });

        $run = app(SystemStatus::class)->run(CoreSystemCheck::TRIGGER_MANUAL);

        $this->assertSame('ok', collect($run->fresh()->checks)->firstWhere('key', 'report')['status']);
        $report = JsServersReport::sole();
        $this->assertSame(['fail', 1, 'manual'], [$report->status, $report->failed, $report->trigger]);
        $this->assertSame('fail', $this->server->fresh()->last_status);
    }

    /**
     * @description Everything about who sends is refused with the same 401 and nothing stored:
     *   missing / malformed headers, a time more than 5 minutes off (both ways), an unknown id, a
     *   blocked server, a wrong signature, another server's key, a body changed after signing. The
     *   answers are identical; the log has the reason, never the body, key or signature.
     * @input The cases above.
     * @output 401 'Report refused.' each; no report; log lines without the key / signature / body.
     */
    public function test_who_sends_is_checked(): void
    {
        $this->registered('srv_ffffffffffffffffffffffff', str_repeat('cd', 32));
        $this->registered('srv_bbbbbbbbbbbbbbbbbbbbbbbb', str_repeat('ef', 32), ['is_blocked' => true]);
        $logged = [];
        Log::shouldReceive('stack')->andReturnSelf();
        Log::shouldReceive('warning')->andReturnUsing(function (string $message) use (&$logged) {
            $logged[] = $message;
        });
        $valid = json_encode($this->body(), JSON_UNESCAPED_SLASHES);
        $cases = [
            'no id'           => $this->send([], ['X-Report-Id' => null]),
            'bad id'          => $this->send([], ['X-Report-Id' => 'srv_XYZ']),
            'no signature'    => $this->send([], ['X-Report-Signature' => null]),
            'bad signature'   => $this->send([], ['X-Report-Signature' => 'md5=abc']),
            'bad nonce'       => $this->send([], ['X-Report-Nonce' => 'short']),
            'bad time'        => $this->send([], ['X-Report-Timestamp' => 'yesterday']),
            'old'             => $this->send([], ['X-Report-Timestamp' => (string) (now()->getTimestamp() - 301)]),
            'future'          => $this->send([], ['X-Report-Timestamp' => (string) (now()->getTimestamp() + 301)]),
            'unknown'         => $this->send(['report_id' => 'srv_aaaaaaaaaaaaaaaaaaaaaaaa'], ['X-Report-Id' => 'srv_aaaaaaaaaaaaaaaaaaaaaaaa']),
            'blocked'         => $this->send(['report_id' => 'srv_bbbbbbbbbbbbbbbbbbbbbbbb'], ['X-Report-Id' => 'srv_bbbbbbbbbbbbbbbbbbbbbbbb'], str_repeat('ef', 32)),
            'wrong key'       => $this->send([], [], str_repeat('00', 32)),
            'other key'       => $this->send([], [], str_repeat('cd', 32)),
            'tampered'        => $this->send(str_replace('"warn"', '"ok"', $valid), [], null, $valid),
        ];

        foreach ($cases as $case => $response) {
            $response->assertStatus(401)->assertExactJson(['message' => 'Report refused.']);
        }
        $this->assertSame(0, JsServersReport::count());
        $this->assertCount(count($cases), $logged);
        foreach ($logged as $line) {
            $this->assertStringStartsWith('JS Servery: report refused (', $line);
            $this->assertStringNotContainsString(str_repeat('ab', 32), $line);
            $this->assertStringNotContainsString('sha256', $line);
            $this->assertStringNotContainsString('database', $line);
        }
        $this->assertStringContainsString('(signature) - srv_0123456789abcdef01234567 from 127.0.0.1', $logged[10]);
        $this->assertStringContainsString('(blocked)', $logged[9]);
    }

    /**
     * @description A report is accepted once: the same nonce again (a replay within the time
     *   window) is 409 and stores nothing more; the next report with a new nonce is accepted.
     * @input The same signed request twice; then a new one.
     * @output 202, 409, 202; 2 reports.
     */
    public function test_a_report_is_accepted_once(): void
    {
        $nonce = str_repeat('1f', 16);
        $timestamp = (string) now()->getTimestamp();
        $this->send([], ['X-Report-Nonce' => $nonce, 'X-Report-Timestamp' => $timestamp])->assertStatus(202);
        $this->send([], ['X-Report-Nonce' => $nonce, 'X-Report-Timestamp' => $timestamp])->assertStatus(409);
        $this->send()->assertStatus(202);

        $this->assertSame(2, JsServersReport::count());
    }

    /**
     * @description A signed body that breaks the format is refused with 422 and nothing stored:
     *   not JSON, another format, another id than the header, unknown states / trigger, a bad run
     *   id / length / time, a run more than a day away (both ways), an unsafe version, too many
     *   checks, a check with a bad key / state / code / values, the same check twice, checks not a
     *   list.
     * @input The bodies above, each correctly signed.
     * @output 422 each; no report; the server unchanged.
     */
    public function test_the_body_is_checked(): void
    {
        Log::shouldReceive('stack')->andReturnSelf();
        Log::shouldReceive('warning');
        $run = $this->body()['run'];
        $check = $run['checks'][0];
        $bodies = [
            'not json'        => '{"format":',
            'format 2'        => ['format' => 2],
            'other id'        => ['report_id' => 'srv_ffffffffffffffffffffffff'],
            'no run'          => ['run' => null],
            'run status'      => ['run' => ['status' => 'great'] + $run],
            'trigger'         => ['run' => ['trigger' => 'cron'] + $run],
            'run id'          => ['run' => ['id' => '42'] + $run],
            'zero id'         => ['run' => ['id' => 0] + $run],
            'length'          => ['run' => ['duration_ms' => -1] + $run],
            'too long'        => ['run' => ['duration_ms' => ReportReceiver::MAX_DURATION_MS + 1] + $run],
            'time'            => ['run' => ['created_at' => 'yesterday'] + $run],
            'impossible time' => ['run' => ['created_at' => '2026-13-45T25:61:00Z'] + $run],
            'far future'      => ['run' => ['created_at' => '2099-01-01T00:00:00Z'] + $run],
            'two days old'    => ['run' => ['created_at' => now()->subDays(2)->toIso8601ZuluString()] + $run],
            'same check'      => ['run' => ['checks' => [$check, ['status' => 'fail', 'code' => 'unreachable'] + $check]] + $run],
            'version'         => ['installation' => ['version' => '../etc', 'environment' => 'production']],
            'environment'     => ['installation' => ['version' => '1', 'environment' => '']],
            'many checks'     => ['run' => ['checks' => array_fill(0, ReportReceiver::MAX_CHECKS + 1, $check)] + $run],
            'check key'       => ['run' => ['checks' => [['key' => 'Bad Key'] + $check]] + $run],
            'check state'     => ['run' => ['checks' => [['status' => 'great'] + $check]] + $run],
            'check code'      => ['run' => ['checks' => [['code' => 'a b'] + $check]] + $run],
            'check values'    => ['run' => ['checks' => [['values' => 'x'] + $check]] + $run],
            'checks map'      => ['run' => ['checks' => ['a' => $check]] + $run],
        ];
        foreach ($bodies as $case => $body) {
            $this->send($body)->assertStatus(422);
        }
        $this->assertSame(0, JsServersReport::count());
        $this->assertNull($this->server->fresh()->last_report_at);

        $this->send(['run' => ['created_at' => null, 'checks' => []] + $run])->assertStatus(202);
        $this->assertSame(['warn', null], [JsServersReport::sole()->status, JsServersReport::sole()->run_at]);
    }

    /**
     * @description A refused report of a known server is remembered on it (time and reason, at most
     *   one write a minute, never updated_at) - shown by its detail; an unknown id writes nothing;
     *   the first accepted report sets first_report_at once.
     * @input A wrong key; again at once; a minute later an old timestamp; blocked; a body that
     *   breaks the format; the same nonce twice; an unknown id; then two valid reports.
     * @output signature (the second within a minute not written); time; blocked; invalid;
     *   replay; updated_at unchanged; nothing for the unknown id; first_report_at = the first
     *   report's time, unchanged by the second.
     */
    public function test_refusals_are_remembered(): void
    {
        Log::shouldReceive('stack')->andReturnSelf();
        Log::shouldReceive('warning');
        $this->travelTo(now()->startOfMinute());
        $reason = fn () => [$this->server->fresh()->refused_reason, (string) $this->server->fresh()->refused_at];

        $this->send([], [], str_repeat('cd', 32))->assertStatus(401);
        $this->assertSame(['signature', (string) now()], $reason());
        $this->travel(30)->seconds();
        $this->send([], ['X-Report-Timestamp' => (string) (now()->getTimestamp() - 3600)])->assertStatus(401);
        $this->assertSame('signature', $reason()[0]);

        $this->travel(31)->seconds();
        $this->send([], ['X-Report-Timestamp' => (string) (now()->getTimestamp() - 3600)])->assertStatus(401);
        $this->assertSame(['time', (string) now()], $reason());
        $this->travel(61)->seconds();
        $this->server->forceFill(['is_blocked' => true])->save();
        $updated = (string) $this->server->fresh()->updated_at;
        $this->send()->assertStatus(401);
        $this->assertSame('blocked', $reason()[0]);
        $this->server->forceFill(['is_blocked' => false])->save();
        $updated = (string) $this->server->fresh()->updated_at;
        $this->travel(61)->seconds();
        $this->send(['format' => 2])->assertStatus(422);
        $this->assertSame('invalid', $reason()[0]);
        $this->assertSame($updated, (string) $this->server->fresh()->updated_at);
        $this->travel(61)->seconds();
        $this->send([], ['X-Report-Nonce' => str_repeat('1', 32)])->assertStatus(202);
        $this->send([], ['X-Report-Nonce' => str_repeat('1', 32)])->assertStatus(409);
        $this->assertSame('replay', $reason()[0]);
        $first = (string) $this->server->fresh()->first_report_at;
        $this->assertSame((string) now(), $first);

        $other = new JsServersServer(['name' => 'X', 'domain' => 'x.cz']);
        $other->forceFill(['report_id' => 'srv_ffffffffffffffffffffffff', 'secret' => str_repeat('ef', 32)])->save();
        $this->send([], ['X-Report-Id' => 'srv_eeeeeeeeeeeeeeeeeeeeeeee'])->assertStatus(401);
        $this->assertNull($other->fresh()->refused_at);

        $this->travel(5)->minutes();
        $this->send()->assertStatus(202);
        $this->assertSame($first, (string) $this->server->fresh()->first_report_at);
        $this->assertSame((string) now(), (string) $this->server->fresh()->last_report_at);
    }

    /**
     * @description Limits: a body over 64 KB is 413 (also when only announced so); one server may
     *   send 20 reports a minute, then 429 with Retry-After (another server is not affected);
     *   requests with an invalid id are refused (401) and count for no server; one address 60 a
     *   minute (the route).
     * @input A 70 KB body; a small body announced as 70 000 bytes; 21 reports of the test server;
     *   one of another server; 21 requests with an invalid id; the route of the endpoint.
     * @output 413 ×2, nothing stored; 20 × 202 + 429; 202 for the other; 21 × 401; middleware
     *   throttle:60,1.
     */
    public function test_the_limits(): void
    {
        Log::shouldReceive('stack')->andReturnSelf();
        Log::shouldReceive('warning');
        $this->send(['padding' => str_repeat('x', 70_000)])->assertStatus(413);
        $this->send([], ['Content-Length' => '70000'])->assertStatus(413);
        $this->assertSame(0, JsServersReport::count());

        for ($i = 0; $i < 20; $i++) {
            $this->send()->assertStatus(202);
        }
        $this->send()->assertStatus(429)->assertHeader('Retry-After');
        $other = $this->registered('srv_ffffffffffffffffffffffff', str_repeat('cd', 32));
        $this->send(['report_id' => $other->report_id], ['X-Report-Id' => $other->report_id], str_repeat('cd', 32))->assertStatus(202);

        for ($i = 0; $i < 21; $i++) {
            $this->send([], ['X-Report-Id' => 'bad'])->assertStatus(401);
        }
        $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === 'api/js-servers/report');
        $this->assertContains('throttle:60,1,js-servers-report', $route->gatherMiddleware());
        $this->assertNotContains('auth:sanctum', $route->gatherMiddleware());
    }

    /**
     * @description Forged reports naming the id of a server (a wrong signature) never use up the
     *   limit of the server - its own reports still come in; replays of its reports neither.
     * @input 25 reports with the id of the test server signed with another key; one replayed
     *   report; then a valid report.
     * @output 25 × 401; 409; 202.
     */
    public function test_forged_reports_cannot_silence_a_server(): void
    {
        Log::shouldReceive('stack')->andReturnSelf();
        Log::shouldReceive('warning');
        for ($i = 0; $i < 25; $i++) {
            $this->send([], [], str_repeat('cd', 32))->assertStatus(401);
        }
        $nonce = bin2hex(random_bytes(16));
        $this->send([], ['X-Report-Nonce' => $nonce])->assertStatus(202);
        $this->send([], ['X-Report-Nonce' => $nonce])->assertStatus(409);

        $this->send()->assertStatus(202);
        $this->assertSame(2, JsServersReport::count());
    }

    /**
     * @description Reports older than 7 days are pruned every hour (the scheduled command);
     *   deleting a server deletes its reports.
     * @input Reports 8 and 6 days old; js-servers:prune; the schedule; the server deleted.
     * @output 'Deleted reports: 1'; 1 left; an hourly entry js-servers-prune; 0 after the delete.
     */
    public function test_old_reports_are_pruned(): void
    {
        foreach ([8, 6] as $days) {
            JsServersReport::query()->create(['server_id' => $this->server->id, 'nonce' => bin2hex(random_bytes(16)), 'received_at' => now()->subDays($days),
                'status' => 'ok', 'trigger' => 'schedule', 'run_id' => $days, 'version' => '1', 'environment' => 'production', 'checks' => []]);
        }

        $this->artisan('js-servers:prune')->expectsOutput('Deleted reports: 1')->assertExitCode(0);
        $this->assertSame(1, JsServersReport::count());
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'js-servers-prune');
        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);

        $this->server->delete();
        $this->assertSame(0, JsServersReport::count());
    }
}
