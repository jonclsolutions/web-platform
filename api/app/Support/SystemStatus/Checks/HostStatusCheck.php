<?php
/**
 * @file HostStatusCheck.php
 * @path app/Support/SystemStatus/Checks/HostStatusCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `host_status`: the state of the host (status/host.json, written by
 *   `deploy.sh host-status` every 10 minutes) is there and fresh - the checks `backups`,
 *   `containers` and `system_updates` read it. Missing = warn (cron of the user deploy not set up
 *   - `deploy.sh install-cron`; always on a local copy, nobody writes it there), not readable as
 *   format 1 = warn, older than `thresholds.host_status_warn_minutes` = warn (cron stopped).
 * @note Values: `minutes` (age of the file).
 * @dependencies HostStatus, config system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\HostStatus;
use App\Support\SystemStatus\SystemCheck;

class HostStatusCheck implements SystemCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'host_status';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $host = HostStatus::read();
        if (is_string($host)) {
            return CheckResult::warn($host);
        }
        $minutes = HostStatus::ageIn($host['written_at'], 60);

        return $minutes > (int) config('system_status.thresholds.host_status_warn_minutes')
            ? CheckResult::warn('stale', ['minutes' => $minutes])
            : CheckResult::ok('ok', ['minutes' => $minutes]);
    }
}
