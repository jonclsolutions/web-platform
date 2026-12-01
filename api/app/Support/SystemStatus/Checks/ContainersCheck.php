<?php
/**
 * @file ContainersCheck.php
 * @path app/Support/SystemStatus/Checks/ContainersCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `containers`: every service of the stack on the host runs (proxy,
 *   app, queue, scheduler, db, redis - `docker compose ps --all` of deploy.sh host-status). A
 *   service not running (exited, restarting, paused, created, dead) = fail, its health check
 *   failing (`unhealthy`) = fail, still starting = warn; Docker did not answer = warn.
 * @note The first problem is named (the service, its state) - the order of compose ps.
 * @note Reads the host status (HostStatus) - without it `skip` (the check host_status warns).
 * @note Values: `running`, `total`; for a problem `service`, `state`.
 * @dependencies HostStatus
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\HostStatus;
use App\Support\SystemStatus\SystemCheck;

class ContainersCheck implements SystemCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'containers';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $host = HostStatus::read();
        if (is_string($host)) {
            return CheckResult::skip('no_host_status');
        }
        $containers = $host['containers'];
        if ($containers === null || $containers === []) {
            return CheckResult::warn('unknown');
        }
        $running = count(array_filter($containers, fn (array $c) => $c['state'] === 'running'));
        $counts = ['running' => $running, 'total' => count($containers)];
        foreach ($containers as $c) {
            if ($c['state'] !== 'running') {
                return CheckResult::fail('stopped', $counts + ['service' => $c['service'], 'state' => $c['state']]);
            }
        }
        foreach ($containers as $c) {
            if ($c['health'] === 'unhealthy') {
                return CheckResult::fail('unhealthy', $counts + ['service' => $c['service']]);
            }
        }
        foreach ($containers as $c) {
            if ($c['health'] === 'starting') {
                return CheckResult::warn('starting', $counts + ['service' => $c['service']]);
            }
        }

        return CheckResult::ok('ok', $counts);
    }
}
