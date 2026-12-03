<?php
/**
 * @file ServerReportController.php
 * @path app/Apps/JsServers/Http/Controllers/ServerReportController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The reports of one server for the admin of JS Servery (sysadmin only - middleware
 *   `sysadmin`): its overview (the server, the newest report with its checks, the history of 7
 *   days by hours - the worst state of each, the 10 newest reports, the settings of the page), the
 *   reports of one hour of the history (a cell of the grid) and one report with its checks.
 * @note Only what the servers reported - states, codes and safe values (ReportReceiver). The hours
 *   of the history are UTC; the database keeps the local time of the application, so an hour asked
 *   for is converted to it (the same as Core → Stav systému).
 * @note An hour without a report after the first report of the server is `silent` in the history
 *   (an outage stands out) - not while the server is blocked; the running hour only once the server
 *   is silent (JsServersServer::state()).
 * @dependencies JsServersServer, JsServersReport, ServerResource, CheckResult
 */

namespace App\Apps\JsServers\Http\Controllers;

use App\Apps\JsServers\Http\Resources\ServerResource;
use App\Apps\JsServers\Models\JsServersReport;
use App\Apps\JsServers\Models\JsServersServer;
use App\Http\Controllers\Controller;
use App\Support\SystemStatus\CheckResult;
use App\Support\Time\AppTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ServerReportController extends Controller
{
    /** @description State of an hour of the history without a report (after the first one). */
    public const SILENT = 'silent';

    /** @description Reports in the list of the newest ones. */
    public const RECENT = 10;

    /** @description Most reports of one hour (6 scheduled + runs by hand). */
    public const HOUR_LIMIT = 100;

    /** @description A whole hour in ISO 8601 (as `history[].hour`). */
    private const HOUR_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:00:00(?:\.0+)?(?:Z|[+-]\d{2}:\d{2})$/';

    /**
     * @description Overview of one server (see the class description).
     * @param string $id Id of the server.
     * @return JsonResponse { data: { server, latest, history, recent, settings } } | 404
     */
    public function index(string $id): JsonResponse
    {
        $server = $this->server($id);
        $latest = JsServersReport::query()->where('server_id', $server->id)->orderByDesc('id')->first();

        return response()->json(['data' => [
            'server'   => (new ServerResource($server))->resolve(),
            'latest'   => $latest ? self::report($latest) : null,
            'history'  => $this->history($server),
            'recent'   => JsServersReport::query()->where('server_id', $server->id)->orderByDesc('id')->limit(self::RECENT)->get()
                ->map(fn (JsServersReport $report) => self::summary($report))->values(),
            'settings' => [
                'retention_days'       => JsServersReport::RETENTION_DAYS,
                'silent_after_minutes' => (int) config('js-servers.silent_after_minutes'),
            ],
        ]]);
    }

    /**
     * @description The reports of one hour of the history, oldest first, without their checks.
     * @param Request $request Query `hour` (ISO 8601 start of an hour, as `history[].hour`).
     * @param string $id Id of the server.
     * @return JsonResponse { data: summary[] } | 404 | 422 HOUR_INVALID
     */
    public function hour(Request $request, string $id): JsonResponse
    {
        $server = $this->server($id);
        $value = $request->query('hour');
        $start = is_string($value) && preg_match(self::HOUR_PATTERN, $value) ? self::parseHour($value) : null;
        if ($start === null) {
            return response()->json(['message' => 'The hour is not valid.', 'error_code' => 'HOUR_INVALID'], 422);
        }

        return response()->json(['data' => JsServersReport::query()
            ->where('server_id', $server->id)
            ->where('received_at', '>=', $start)
            ->where('received_at', '<', $start->copy()->addHour())
            ->orderBy('id')
            ->limit(self::HOUR_LIMIT)
            ->get()
            ->map(fn (JsServersReport $report) => self::summary($report))
            ->values()]);
    }

    /**
     * @description One report of the server with its checks.
     * @param string $id Id of the server.
     * @param string $reportId Id of the report.
     * @return JsonResponse { data: report } | 404 (also a report of another server)
     */
    public function show(string $id, string $reportId): JsonResponse
    {
        $server = $this->server($id);
        $report = self::digits($reportId)
            ? JsServersReport::query()->where('server_id', $server->id)->find((int) $reportId)
            : null;
        abort_if($report === null, 404, 'Not found.');

        return response()->json(['data' => self::report($report)]);
    }

    /**
     * @description A report without its checks.
     * @param JsServersReport $report Stored report.
     * @return array<string, mixed>
     */
    public static function summary(JsServersReport $report): array
    {
        return [
            'id'          => (int) $report->id,
            'status'      => (string) $report->status,
            'trigger'     => (string) $report->trigger,
            'received_at' => AppTime::api($report->received_at),
            'run_at'      => AppTime::api($report->run_at),
            'duration_ms' => (int) $report->duration_ms,
            'version'     => (string) $report->version,
            'environment' => (string) $report->environment,
            'failed'      => (int) $report->failed,
            'warnings'    => (int) $report->warnings,
        ];
    }

    /**
     * @description A report with its checks.
     * @param JsServersReport $report Stored report.
     * @return array<string, mixed>
     */
    public static function report(JsServersReport $report): array
    {
        return self::summary($report) + ['checks' => array_values(array_map(fn (array $check) => [
            'key'    => (string) ($check['key'] ?? ''),
            'status' => (string) ($check['status'] ?? CheckResult::FAIL),
            'code'   => (string) ($check['code'] ?? ''),
            'values' => (object) CheckResult::values((array) ($check['values'] ?? [])),
        ], $report->checks ?? []))];
    }

    /**
     * @description The history of 7 days by hours: the worst state of every hour, the number of
     *   reports and the id of the newest of its worst reports; the hours without a report after the
     *   first one are `silent` (see the class description), oldest first.
     * @param JsServersServer $server The server.
     * @return array<int, array{hour: string, status: string, runs: int, report_id: int|null}>
     */
    private function history(JsServersServer $server): array
    {
        $rank = array_flip(CheckResult::STATES);
        $hours = [];
        JsServersReport::query()
            ->select(['id', 'status', 'received_at'])
            ->where('server_id', $server->id)
            ->where('received_at', '>=', now()->subDays(JsServersReport::RETENTION_DAYS))
            ->orderBy('id')
            ->each(function (JsServersReport $report) use (&$hours, $rank) {
                $hour = $report->received_at->copy()->utc()->startOfHour()->toIso8601ZuluString();
                $entry = $hours[$hour] ?? ['hour' => $hour, 'status' => CheckResult::OK, 'runs' => 0, 'report_id' => $report->id];
                $entry['runs']++;
                if (($rank[$report->status] ?? 0) >= ($rank[$entry['status']] ?? 0)) {
                    $entry['status'] = $report->status;
                    $entry['report_id'] = $report->id;
                }
                $hours[$hour] = $entry;
            }, 500);

        foreach ($this->silentHours($server) as $hour) {
            $hours[$hour] ??= ['hour' => $hour, 'status' => self::SILENT, 'runs' => 0, 'report_id' => null];
        }
        ksort($hours);

        return array_values($hours);
    }

    /**
     * @description The hours (UTC, ISO 8601) in which the server could have reported: from the hour
     *   of its first report (at most 7 days back) to the last whole hour - and the running one when
     *   the server is silent - but not from the hour it was blocked.
     * @param JsServersServer $server The server.
     * @return array<int, string>
     */
    private function silentHours(JsServersServer $server): array
    {
        if ($server->first_report_at === null) {
            return [];
        }
        $from = $server->first_report_at->copy()->utc()->startOfHour()
            ->max(now()->utc()->subDays(JsServersReport::RETENTION_DAYS)->startOfHour()->addHour());
        $current = now()->utc()->startOfHour();
        $until = $server->state() === JsServersServer::STATE_SILENT ? $current : $current->copy()->subHour();
        if ($server->is_blocked && $server->blocked_at !== null) {
            $until = $until->min($server->blocked_at->copy()->utc()->startOfHour()->subHour());
        }
        $list = [];
        for ($hour = $from->copy(); $hour->lte($until); $hour->addHour()) {
            $list[] = $hour->toIso8601ZuluString();
        }

        return $list;
    }

    /**
     * @description A server by its id, 404 for anything else.
     * @param string $id Id from the URL.
     * @return JsServersServer
     */
    private function server(string $id): JsServersServer
    {
        $server = self::digits($id) ? JsServersServer::query()->find((int) $id) : null;
        abort_if($server === null, 404, 'Not found.');

        return $server;
    }

    /**
     * @description Whether an id from the URL is a number the database can hold.
     * @param string $id Value.
     * @return bool
     */
    private static function digits(string $id): bool
    {
        return ctype_digit($id) && strlen($id) <= 18;
    }

    /**
     * @description Start of an hour from its ISO text in the time zone of the application (UTC,
     *   as the database keeps the times - issue #86) - null for an impossible date.
     * @param string $value ISO text matching HOUR_PATTERN.
     * @return Carbon|null
     */
    private static function parseHour(string $value): ?Carbon
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d\\TH:i:sP', preg_replace('/\.0+(?=Z|[+-])/', '', $value) ?? '');
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return Carbon::instance($date)->setTimezone((string) config('app.timezone'));
    }
}
