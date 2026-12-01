<?php

/**
 * @file ServerReportApiTest.php
 * @path api/tests/Apps/JsServers/Feature/ServerReportApiTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The reports of one server in the admin of JS Servery (ServerReportController) and
 *   the state of a server in the list: sysadmin only; the overview (newest report with checks,
 *   history by UTC hours with the worst state, 10 newest, settings); the reports of an hour
 *   (converted to the local time of the database); one report (never of another server); the
 *   states blocked / never / silent / ok / warn / fail.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\JsServers\Feature;

use App\Apps\JsServers\Models\JsServersLog;
use App\Apps\JsServers\Models\JsServersReport;
use App\Apps\JsServers\Models\JsServersServer;
use App\Models\Core\CoreLog;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * @description /api/js-servers/servers/{id}/reports….
 */
class ServerReportApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
    }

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
     * @description A stored report of the server.
     * @param JsServersServer $server The server.
     * @param string $status State.
     * @param Carbon $at Time it came (local time of the application).
     * @return JsServersReport
     */
    private function report(JsServersServer $server, string $status, Carbon $at): JsServersReport
    {
        return JsServersReport::query()->create([
            'server_id' => $server->id, 'nonce' => bin2hex(random_bytes(16)), 'received_at' => $at, 'status' => $status,
            'trigger' => 'schedule', 'run_id' => random_int(1, 9999), 'run_at' => $at, 'duration_ms' => 300, 'version' => '2026.12.1',
            'environment' => 'production', 'failed' => $status === 'fail' ? 1 : 0, 'warnings' => $status === 'warn' ? 1 : 0,
            'checks' => [['key' => 'disk_space', 'status' => $status, 'code' => $status === 'ok' ? 'ok' : 'low', 'values' => ['free_percent' => 9.5]]],
        ]);
    }

    /**
     * @description The endpoints are the sysadmin's only.
     * @input An account with every permission; the three endpoints.
     * @output 403 ×3.
     */
    public function test_only_the_sysadmin(): void
    {
        $server = $this->server();
        $this->signIn($this->userWith(['view-core', 'sysadmin', 'view-js-servers', 'js-servers-view-logs']));
        $this->getJson("/api/js-servers/servers/{$server->id}/reports")->assertForbidden();
        $this->getJson("/api/js-servers/servers/{$server->id}/reports/hour?hour=2026-12-01T14:00:00Z")->assertForbidden();
        $this->getJson("/api/js-servers/servers/{$server->id}/reports/1")->assertForbidden();
    }

    /**
     * @description The overview: the server, the newest report with its checks, the history by UTC
     *   hours (worst state, count, the id of the newest worst report), at most 10 newest, the
     *   settings; without a report: latest null, empty history. Unknown ids 404.
     * @input Reports at 15:00 ok, 15:10 fail, 15:20 ok, 16:00 warn (Prague, 1 December) + 8 more
     *   at 17:xx; a server without reports; ids 999 and abc.
     * @output latest = the newest; history 14:00Z fail ×3 (id of 15:10), 15:00Z warn ×1, 16:00Z;
     *   recent 10 newest first; settings 7 / 30; empty: latest null, []; 404 ×2.
     */
    public function test_the_overview(): void
    {
        $this->travelTo('2026-12-01T18:00:00Z');
        $server = $this->server();
        $this->report($server, 'ok', now()->setTime(15, 0));
        $fail = $this->report($server, 'fail', now()->setTime(15, 10));
        $this->report($server, 'ok', now()->setTime(15, 20));
        $this->report($server, 'warn', now()->setTime(16, 0));
        for ($i = 0; $i < 8; $i++) {
            $newest = $this->report($server, 'ok', now()->setTime(17, $i));
        }
        $this->signIn($this->sysadmin());

        $data = $this->getJson("/api/js-servers/servers/{$server->id}/reports")->assertOk()->json('data');

        $this->assertSame($server->id, $data['server']['id']);
        $this->assertSame([$newest->id, 'ok', 'disk_space'], [$data['latest']['id'], $data['latest']['status'], $data['latest']['checks'][0]['key']]);
        $this->assertSame(['free_percent' => 9.5], $data['latest']['checks'][0]['values']);
        $this->assertSame([
            ['hour' => '2026-12-01T14:00:00Z', 'status' => 'fail', 'runs' => 3, 'report_id' => $fail->id],
            ['hour' => '2026-12-01T15:00:00Z', 'status' => 'warn', 'runs' => 1],
            ['hour' => '2026-12-01T16:00:00Z', 'status' => 'ok', 'runs' => 8],
        ], array_map(fn ($h) => $h['hour'] === '2026-12-01T14:00:00Z' ? $h : array_diff_key($h, ['report_id' => 1]), $data['history']));
        $this->assertCount(10, $data['recent']);
        $this->assertSame($newest->id, $data['recent'][0]['id']);
        $this->assertArrayNotHasKey('checks', $data['recent'][0]);
        $this->assertSame(['retention_days' => 7, 'silent_after_minutes' => 30], $data['settings']);

        $empty = $this->server('bbbb');
        $this->getJson("/api/js-servers/servers/{$empty->id}/reports")->assertOk()->assertJsonPath('data.latest', null)->assertJsonPath('data.history', []);
        $this->getJson('/api/js-servers/servers/999/reports')->assertNotFound();
        $this->getJson('/api/js-servers/servers/abc/reports')->assertNotFound();
    }

    /**
     * @description The reports of an hour of the grid (UTC, converted to the local time of the
     *   database): the cell 14:00Z = 15:00-15:59 Prague, oldest first; an empty hour []; anything
     *   else than a whole hour 422; one report with its checks; a report of another server 404.
     * @input Reports at 15:00, 15:10, 16:00 Prague; hour 14:00Z; 03:00Z; 'abc', 14:30Z, month 13;
     *   GET one; the same id under another server.
     * @output [15:00, 15:10]; []; 422 HOUR_INVALID ×3; the report with checks; 404.
     */
    public function test_the_reports_of_an_hour_and_one_report(): void
    {
        $this->travelTo('2026-12-01T18:00:00Z');
        $server = $this->server();
        $first = $this->report($server, 'ok', now()->setTime(15, 0));
        $second = $this->report($server, 'fail', now()->setTime(15, 10));
        $this->report($server, 'ok', now()->setTime(16, 0));
        $this->signIn($this->sysadmin());

        $runs = $this->getJson("/api/js-servers/servers/{$server->id}/reports/hour?hour=2026-12-01T14:00:00Z")->assertOk()->json('data');
        $this->assertSame([$first->id, $second->id], array_column($runs, 'id'));
        $this->getJson("/api/js-servers/servers/{$server->id}/reports/hour?hour=2026-12-01T03:00:00Z")->assertOk()->assertExactJson(['data' => []]);
        foreach (['abc', '2026-12-01T14:30:00Z', '2026-13-01T14:00:00Z'] as $bad) {
            $this->getJson("/api/js-servers/servers/{$server->id}/reports/hour?hour=" . urlencode($bad))->assertStatus(422)->assertJsonPath('error_code', 'HOUR_INVALID');
        }

        $this->getJson("/api/js-servers/servers/{$server->id}/reports/{$second->id}")->assertOk()
            ->assertJsonPath('data.status', 'fail')->assertJsonPath('data.checks.0.code', 'low');
        $other = $this->server('bbbb');
        $this->getJson("/api/js-servers/servers/{$other->id}/reports/{$second->id}")->assertNotFound();
        $this->getJson("/api/js-servers/servers/{$server->id}/reports/abc")->assertNotFound();
    }

    /**
     * @description The state of a server in the list: blocked; never reported; silent after 30
     *   minutes without a report; else the state of the last report.
     * @input Servers: blocked; new; last report 31 min ago (ok); 5 min ago with ok / warn / fail.
     * @output blocked, never, silent, ok, warn, fail.
     */
    public function test_the_state_of_a_server(): void
    {
        $this->server('a1', ['is_blocked' => true, 'last_report_at' => now(), 'last_status' => 'ok']);
        $this->server('a2');
        $this->server('a3', ['last_report_at' => now()->subMinutes(31), 'last_status' => 'ok']);
        foreach (['ok' => 'a4', 'warn' => 'a5', 'fail' => 'a6'] as $status => $suffix) {
            $this->server($suffix, ['last_report_at' => now()->subMinutes(5), 'last_status' => $status]);
        }
        $this->signIn($this->sysadmin());

        $states = collect($this->getJson('/api/js-servers/servers')->json('data'))->pluck('state', 'domain')->all();

        $this->assertSame(['a1.cz' => 'blocked', 'a2.cz' => 'never', 'a3.cz' => 'silent', 'a4.cz' => 'ok', 'a5.cz' => 'warn', 'a6.cz' => 'fail'], $states);
    }

    /**
     * @description Downloading a report (the "⋯" menu of the detail) loads it with `?export=`: the
     *   server writes one row to the log of JS Servery (never Core → Logs); an unknown format is
     *   not logged.
     * @input GET …/reports/{id}?export=txt; ?export=json; ?export=pdf.
     * @output 200 ×3; 2 rows export_txt / export_json, module Export, the path in the description;
     *   no row in core_logs.
     */
    public function test_a_download_is_logged(): void
    {
        $server = $this->server();
        $report = $this->report($server, 'fail', now());
        $this->signIn($this->sysadmin());

        foreach (['txt', 'json', 'pdf'] as $format) {
            $this->getJson("/api/js-servers/servers/{$server->id}/reports/{$report->id}?export={$format}")->assertOk()->assertJsonPath('data.id', $report->id);
        }

        $logs = JsServersLog::query()->orderBy('id')->get();
        $this->assertSame(['export_txt', 'export_json'], $logs->pluck('event_type')->all());
        $this->assertSame(['Export', 'Export'], $logs->pluck('module')->all());
        $this->assertStringContainsString("api/js-servers/servers/{$server->id}/reports/{$report->id}", (string) $logs[0]->description);
        $this->assertSame(0, CoreLog::query()->where('description', 'like', '%js-servers%')->count());
    }
}
