<?php
/**
 * @file RealtimeCheck.php
 * @path app/Support/SystemStatus/Checks/RealtimeCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `realtime`: the server of the instant updates (container `realtime`,
 *   Laravel Reverb) answers its health address inside the Docker network, and the signals of the
 *   last hour were delivered. A stopped server is not an outage - every page falls back to its
 *   polling - so it is a warning; switched off (REALTIME_ENABLED=false) = skip.
 * @note Values: `count` of failed sends only (RealtimeHub::sendErrors()) - never a signal.
 * @dependencies Http, config/realtime.php, RealtimeHub
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\Realtime\RealtimeHub;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;
use Illuminate\Support\Facades\Http;
use Throwable;

class RealtimeCheck implements SystemCheck
{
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
            $up = Http::timeout(2)->connectTimeout(2)
                ->get(config('realtime.internal_url') . config('realtime.path') . '/up')
                ->successful();
        } catch (Throwable) {
            $up = false;
        }
        if (!$up) {
            return CheckResult::warn('unreachable');
        }
        $errors = RealtimeHub::sendErrors();

        return $errors > 0 ? CheckResult::warn('send_errors', ['count' => $errors]) : CheckResult::ok();
    }
}
