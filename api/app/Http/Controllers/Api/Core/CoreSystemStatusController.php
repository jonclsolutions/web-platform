<?php
/**
 * @file CoreSystemStatusController.php
 * @path app/Http/Controllers/Api/Core/CoreSystemStatusController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API of Core → Stav systému (the system status of this installation):
 *   - index: the newest run with every check, the history of 7 days by hours (the worst state of
 *     every hour and its worst run), the last runs, the limits of the checks, whether the checks
 *     stopped running and when the next run by hand is possible;
 *   - hour: the runs of one hour of the history (a cell of the grid - every run of that hour, to
 *     find the one that failed);
 *   - show: one stored run with every check (a run of the history);
 *   - check: runs the checks now ("Zkontrolovat teď") - once per `manual_cooldown_seconds` over
 *     all accounts (429 CHECK_TOO_SOON with `retry_after`), written to the core log;
 *   - notifications / updateNotifications: the own choice of the e-mails of the system status
 *     (only the signed-in account, written to the core log).
 * @note STRICTLY the sysadmin role: every route of this controller is behind the `sysadmin`
 *   middleware (EnsureSysadmin) - no permission key opens it. The answers hold only states,
 *   codes and safe values of the checks (CheckResult) - no secrets, paths, hosts or error texts.
 * @note The cooldown of the button is read from the database (the newest manual run), not from
 *   the cache - the cache is one of the checked services. Two clicks in the same moment may both
 *   run; that costs a few seconds and nothing else.
 * @dependencies SystemStatus, CoreSystemCheck, LogsActivity, CoreLog.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemStatus;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CoreSystemStatusController extends Controller
{
    use LogsActivity;

    /** @description Module of the core log rows. */
    private const LOG_MODULE = 'CoreSystemStatus';

    /**
     * @description Runs in the list of the last runs - the newest ones only; every older run is
     *   reached through its hour of the history (hour()).
     */
    public const RECENT_RUNS = 10;

    /** @description Most runs of one hour (6 scheduled + the runs by hand, one a minute at most). */
    public const HOUR_RUNS_LIMIT = 100;

    /** @description A whole hour in ISO 8601: date, hour, `:00:00`, `Z` or an offset. */
    private const HOUR_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:00:00(?:\.0+)?(?:Z|[+-]\d{2}:\d{2})$/';

    /**
     * @description The newest run, the history and the settings of the page.
     * @return JsonResponse { data: { latest, stale, history, recent, settings, manual_retry_after } }
     */
    public function index(): JsonResponse
    {
        $latest = CoreSystemCheck::query()->orderByDesc('id')->first();
        $staleAfter = (int) config('system_status.stale_after_minutes');

        return response()->json(['data' => [
            'latest'             => $latest ? self::run($latest) : null,
            'stale'              => $latest === null || $latest->created_at === null || $latest->created_at->lt(now()->subMinutes($staleAfter)),
            'history'            => $this->history(),
            'recent'             => CoreSystemCheck::query()->orderByDesc('id')->limit(self::RECENT_RUNS)->get()
                ->map(fn (CoreSystemCheck $run) => self::summary($run))->values(),
            'settings'           => [
                'interval_minutes'        => (int) config('system_status.interval_minutes'),
                'retention_days'          => (int) config('system_status.retention_days'),
                'manual_cooldown_seconds' => (int) config('system_status.manual_cooldown_seconds'),
                'stale_after_minutes'     => $staleAfter,
                'thresholds'              => array_map('intval', (array) config('system_status.thresholds', [])),
            ],
            'manual_retry_after' => $this->retryAfter(),
        ]]);
    }

    /**
     * @description The runs of one hour of the history, oldest first, without their checks.
     * @param Request $request Query `hour`: the start of the hour, ISO 8601 with minutes and
     *   seconds 0 (e.g. 2026-12-01T15:00:00Z, as `history[].hour` of index()).
     * @return JsonResponse { data: summary[] } | 422 HOUR_INVALID
     */
    public function hour(Request $request): JsonResponse
    {
        $value = $request->query('hour');
        $start = is_string($value) && preg_match(self::HOUR_PATTERN, $value) ? self::parseHour($value) : null;
        if ($start === null) {
            return response()->json(['message' => 'The hour is not valid.', 'error_code' => 'HOUR_INVALID'], 422);
        }

        return response()->json(['data' => CoreSystemCheck::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->copy()->addHour())
            ->orderBy('id')
            ->limit(self::HOUR_RUNS_LIMIT)
            ->get()
            ->map(fn (CoreSystemCheck $run) => self::summary($run))
            ->values()]);
    }

    /**
     * @description Start of an hour from its ISO text - null for an impossible date (month 13,
     *   hour 25 …), which PHP would otherwise roll over into another hour.
     * @param string $value ISO text matching HOUR_PATTERN.
     * @return Carbon|null The hour in the time zone of the application (config app.timezone - UTC,
     *   as the database stores the times, issue #86), so the query uses it too.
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

    /**
     * @description One stored run with every check.
     * @param string $id Id of the run (digits).
     * @return JsonResponse { data: run } | 404
     */
    public function show(string $id): JsonResponse
    {
        $run = ctype_digit($id) && strlen($id) <= 18 ? CoreSystemCheck::query()->find((int) $id) : null;
        if ($run === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return response()->json(['data' => self::run($run)]);
    }

    /**
     * @description Runs the checks now (see the class description).
     * @param Request $request Signed-in sysadmin.
     * @param SystemStatus $status Runner of the checks.
     * @return JsonResponse 201 { data: run } | 429 { message, error_code: CHECK_TOO_SOON, retry_after }
     */
    public function check(Request $request, SystemStatus $status): JsonResponse
    {
        $wait = $this->retryAfter();
        if ($wait > 0) {
            return response()->json([
                'message'     => 'The checks were run a moment ago - try again later.',
                'error_code'  => 'CHECK_TOO_SOON',
                'retry_after' => $wait,
            ], 429)->header('Retry-After', (string) $wait);
        }

        $run = $status->run(CoreSystemCheck::TRIGGER_MANUAL);
        $this->logAction($request, CoreLog::class, 'system_check_run', self::LOG_MODULE, 'System checks run by hand', (int) $run->id, 'CoreSystemCheck');

        return response()->json(['data' => self::run($run)], 201);
    }

    /**
     * @description The own choice of the e-mails of the system status.
     * @param Request $request Signed-in sysadmin.
     * @return JsonResponse { data: { email: bool } }
     */
    public function notifications(Request $request): JsonResponse
    {
        return response()->json(['data' => ['email' => (bool) $request->user()->notify_system_status]]);
    }

    /**
     * @description Switches the e-mails of the system status on / off for the signed-in account
     *   only (an administrator never switches them for somebody else - there is no account id).
     * @param Request $request { email: boolean }
     * @return JsonResponse { data: { email: bool } } | 422
     */
    public function updateNotifications(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'boolean']]);
        $user = $request->user();
        $email = (bool) $validated['email'];

        if ((bool) $user->notify_system_status !== $email) {
            $user->forceFill(['notify_system_status' => $email])->save();
            $this->logAction($request, CoreLog::class, 'system_status_notifications_updated', self::LOG_MODULE,
                $email ? 'E-mails of the system status switched on' : 'E-mails of the system status switched off', (int) $user->id, 'User');
        }

        return response()->json(['data' => ['email' => $email]]);
    }

    /**
     * @description Seconds until the next run by hand is allowed (0 = now).
     * @return int
     */
    private function retryAfter(): int
    {
        $last = CoreSystemCheck::query()->where('trigger', CoreSystemCheck::TRIGGER_MANUAL)->orderByDesc('id')->value('created_at');
        if ($last === null) {
            return 0;
        }
        $elapsed = Carbon::parse($last)->diffInSeconds(now(), false);

        return max(0, (int) ceil((int) config('system_status.manual_cooldown_seconds') - max(0, $elapsed)));
    }

    /**
     * @description The history of `retention_days` by hours: the worst state of every hour, the
     *   number of runs and the id of the newest of its worst runs (opened by a click).
     * @return array<int, array{hour: string, status: string, runs: int, run_id: int}>
     */
    private function history(): array
    {
        $rank = array_flip(CheckResult::STATES);
        $hours = [];
        CoreSystemCheck::query()
            ->select(['id', 'status', 'created_at'])
            ->where('created_at', '>=', now()->subDays((int) config('system_status.retention_days')))
            ->orderBy('id')
            ->each(function (CoreSystemCheck $run) use (&$hours, $rank) {
                $hour = $run->created_at->copy()->utc()->startOfHour()->toIso8601ZuluString();
                $entry = $hours[$hour] ?? ['hour' => $hour, 'status' => CheckResult::OK, 'runs' => 0, 'run_id' => $run->id];
                $entry['runs']++;
                if (($rank[$run->status] ?? 0) >= ($rank[$entry['status']] ?? 0)) {
                    $entry['status'] = $run->status;
                    $entry['run_id'] = $run->id;
                }
                $hours[$hour] = $entry;
            }, 500);

        return array_values($hours);
    }

    /**
     * @description A run with every check (the detail).
     * @param CoreSystemCheck $run Stored run.
     * @return array<string, mixed>
     */
    public static function run(CoreSystemCheck $run): array
    {
        return self::summary($run) + ['checks' => array_values(array_map(fn (array $check) => [
            'key'    => (string) ($check['key'] ?? ''),
            'status' => (string) ($check['status'] ?? CheckResult::FAIL),
            'code'   => (string) ($check['code'] ?? ''),
            'values' => (object) CheckResult::values((array) ($check['values'] ?? [])),
        ], $run->checks ?? []))];
    }

    /**
     * @description A run without its checks (the list of the last runs).
     * @param CoreSystemCheck $run Stored run.
     * @return array{id: int, status: string, trigger: string, created_at: string|null, duration_ms: int, failed: int, warnings: int}
     */
    public static function summary(CoreSystemCheck $run): array
    {
        return [
            'id'          => (int) $run->id,
            'status'      => (string) $run->status,
            'trigger'     => (string) $run->trigger,
            'created_at'  => AppTime::api($run->created_at),
            'duration_ms' => (int) $run->duration_ms,
            'failed'      => count($run->keysWith(CheckResult::FAIL)),
            'warnings'    => count($run->keysWith(CheckResult::WARN)),
        ];
    }
}
