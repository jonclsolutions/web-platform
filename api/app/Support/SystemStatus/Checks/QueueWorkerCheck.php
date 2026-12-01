<?php
/**
 * @file QueueWorkerCheck.php
 * @path app/Support/SystemStatus/Checks/QueueWorkerCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `queue_worker`: the queue worker (container `queue`, `queue:work`)
 *   is alive - its last sign of life (SystemHeartbeat::QUEUE, written between the jobs) is younger
 *   than `thresholds.queue_warn_minutes` / `queue_fail_minutes`. A stopped worker = queued e-mails
 *   (activation links, 2FA codes in the queue, alerts) are never sent. A queue that runs the jobs
 *   at once (`sync`, `null`) has no worker = skip.
 * @note Values: `minutes`, `driver`.
 * @dependencies HeartbeatCheck, config queue / system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemHeartbeat;

class QueueWorkerCheck extends HeartbeatCheck
{
    /** @description Queue drivers without a worker. */
    public const NO_WORKER_DRIVERS = ['sync', 'null'];

    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'queue_worker';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        $connection = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$connection}.driver", $connection);
        if (in_array($driver, self::NO_WORKER_DRIVERS, true)) {
            return CheckResult::skip('no_worker', ['driver' => $driver]);
        }

        return $this->byAge(['driver' => $driver]);
    }

    /** @description See HeartbeatCheck::beat(). */
    protected function beat(): string
    {
        return SystemHeartbeat::QUEUE;
    }

    /** @description See HeartbeatCheck::warnMinutes(). */
    protected function warnMinutes(): int
    {
        return (int) config('system_status.thresholds.queue_warn_minutes');
    }

    /** @description See HeartbeatCheck::failMinutes(). */
    protected function failMinutes(): int
    {
        return (int) config('system_status.thresholds.queue_fail_minutes');
    }
}
