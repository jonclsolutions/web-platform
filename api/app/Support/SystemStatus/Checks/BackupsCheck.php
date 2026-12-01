<?php
/**
 * @file BackupsCheck.php
 * @path app/Support/SystemStatus/Checks/BackupsCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `backups`: the backups of deploy.sh on the host (the nightly one at
 *   02:40 and the one before every release; a backup counts when it is complete - with its
 *   SHA256SUMS). No backup = fail, the newest older than `thresholds.backup_fail_hours` = fail (the
 *   nightly one did not run); the copy outside the server (BACKUP_REMOTE) failed or is older than
 *   the same limit = warn. Without BACKUP_REMOTE, or before its first copy, the result is still ok
 *   (the page says so).
 * @note Reads the host status (HostStatus) - without it `skip` (the check host_status warns).
 * @note Values: `hours` (age of the newest), `count`, `remote_hours` (age of the last copy outside).
 * @dependencies HostStatus, config system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\HostStatus;
use App\Support\SystemStatus\SystemCheck;

class BackupsCheck implements SystemCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'backups';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $host = HostStatus::read();
        if (is_string($host)) {
            return CheckResult::skip('no_host_status');
        }
        $backups = $host['backups'];
        if ($backups['latest_at'] === null || $backups['count'] === 0) {
            return CheckResult::fail('none');
        }
        $limit = (int) config('system_status.thresholds.backup_fail_hours');
        $values = ['hours' => HostStatus::ageIn($backups['latest_at'], 3600), 'count' => $backups['count']];
        if ($values['hours'] > $limit) {
            return CheckResult::fail('old', $values);
        }

        return match ($backups['remote']) {
            'off'     => CheckResult::ok('local_only', $values),
            'unknown' => CheckResult::ok('remote_pending', $values),
            'failed'  => CheckResult::warn('remote_failed', $values),
            default   => $this->remote($backups['remote_at'], $limit, $values),
        };
    }

    /**
     * @description A copy outside the server that went well: ok, or warn when it is old.
     * @param int|null $at Time of the copy.
     * @param int $limit backup_fail_hours.
     * @param array<string, int> $values Values of the local backups.
     * @return CheckResult
     */
    private function remote(?int $at, int $limit, array $values): CheckResult
    {
        if ($at === null) {
            return CheckResult::warn('remote_old', $values);
        }
        $values['remote_hours'] = HostStatus::ageIn($at, 3600);

        return $values['remote_hours'] > $limit ? CheckResult::warn('remote_old', $values) : CheckResult::ok('ok', $values);
    }
}
