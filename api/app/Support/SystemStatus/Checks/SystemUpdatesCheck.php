<?php
/**
 * @file SystemUpdatesCheck.php
 * @path app/Support/SystemStatus/Checks/SystemUpdatesCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `system_updates`: the security updates of the operating system of
 *   the host (Ubuntu - bootstrap.sh sets up unattended-upgrades, which installs them every day).
 *   Updates waiting longer than `thresholds.updates_warn_days` = warn (the automatic updates do
 *   not run); a restart required (a new kernel or library is installed but not running) = warn;
 *   the updates cannot be read (apt on the host failed) = warn. Updates waiting for a shorter time
 *   are ok - the next night installs them.
 * @note Reads the host status (HostStatus) - without it `skip` (the check host_status warns).
 * @note Values: `count` (waiting updates), `days` (how long they / the restart wait), `reboot`.
 * @dependencies HostStatus, config system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\HostStatus;
use App\Support\SystemStatus\SystemCheck;

class SystemUpdatesCheck implements SystemCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'system_updates';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $host = HostStatus::read();
        if (is_string($host)) {
            return CheckResult::skip('no_host_status');
        }
        $updates = $host['updates'];
        if ($updates['security'] === null) {
            return CheckResult::warn('unknown');
        }
        $count = max(0, $updates['security']);
        $waiting = $count > 0 ? HostStatus::ageIn($updates['security_since'] ?? now()->getTimestamp(), 86400) : 0;
        if ($count > 0 && $waiting > (int) config('system_status.thresholds.updates_warn_days')) {
            return CheckResult::warn('security_late', ['count' => $count, 'days' => $waiting, 'reboot' => $updates['reboot_required']]);
        }
        if ($updates['reboot_required']) {
            $days = $updates['reboot_since'] === null ? 0 : HostStatus::ageIn($updates['reboot_since'], 86400);

            return CheckResult::warn('reboot', ['count' => $count, 'days' => $days, 'reboot' => true]);
        }
        if ($count > 0) {
            return CheckResult::ok('pending', ['count' => $count, 'days' => $waiting, 'reboot' => false]);
        }

        return CheckResult::ok('ok', ['count' => 0]);
    }
}
