<?php
/**
 * @file RealtimeCheck.php
 * @path app/Support/SystemStatus/Checks/RealtimeCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `realtime`: the server of the instant updates (container `realtime`,
 *   Laravel Reverb) answers inside the Docker network, accepts the API's signature, and the
 *   signals of the last hour were delivered. A stopped server is not an outage - every page falls
 *   back to its polling - so it is a warning; switched off (REALTIME_ENABLED=false) = skip.
 * @note Codes: ok | disabled | unreachable (no answer) | signature (the server answers but refuses
 *   the signature - every signal is lost: laravel/reverb older than 1.8.1, or another APP_KEY in
 *   the container) | busy (at least BUSY_PERCENT % of REVERB_APP_MAX_CONNECTIONS taken - a
 *   browser may not connect any more, audit R-10) | send_errors. Also run by
 *   `php artisan realtime:check` (deploy.sh).
 * @note Values: `count` of failed sends; `connections` / `max` when busy - never a signal.
 * @dependencies PusherPublisher::probe(), config/realtime.php, RealtimeHub
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\Realtime\PusherPublisher;
use App\Support\Realtime\RealtimeHub;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;
use Throwable;

class RealtimeCheck implements SystemCheck
{
    /** @description Share of the connection limit that is already a warning (%). */
    public const BUSY_PERCENT = 80;

    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'realtime';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        if (!config('realtime.enabled')) {
            return CheckResult::skip('disabled');
        }
        try {
            ['status' => $status, 'connections' => $connections] = app(PusherPublisher::class)->probe();
        } catch (Throwable) {
            return CheckResult::warn('unreachable');
        }
        if ($status === 401 || $status === 403) {
            return CheckResult::warn('signature');
        }
        if ($status < 200 || $status >= 300) {
            return CheckResult::warn('unreachable');
        }
        $max = (int) config('reverb.apps.apps.0.max_connections', 0);
        if ($connections !== null && $max > 0 && $connections * 100 >= $max * self::BUSY_PERCENT) {
            return CheckResult::warn('busy', ['connections' => $connections, 'max' => $max]);
        }
        $errors = RealtimeHub::sendErrors();
        if ($errors > 0) {
            return CheckResult::warn('send_errors', ['count' => $errors]);
        }

        return CheckResult::ok();
    }
}
