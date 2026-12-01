<?php
/**
 * @file SchedulerCheck.php
 * @path app/Support/SystemStatus/Checks/SchedulerCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `scheduler`: the scheduler (container `scheduler`, `schedule:work`)
 *   runs - its beat (SystemHeartbeat::SCHEDULER, every minute, routes/console.php) is younger than
 *   `thresholds.scheduler_warn_minutes` / `scheduler_fail_minutes`. A stopped scheduler = no
 *   GDPR clean-up, no clean-up of tokens and files, and no automatic system checks.
 * @note Values: `minutes`.
 * @dependencies HeartbeatCheck, config system_status.thresholds
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemHeartbeat;

class SchedulerCheck extends HeartbeatCheck
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'scheduler';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        return $this->byAge();
    }

    /** @description See HeartbeatCheck::beat(). */
    protected function beat(): string
    {
        return SystemHeartbeat::SCHEDULER;
    }

    /** @description See HeartbeatCheck::warnMinutes(). */
    protected function warnMinutes(): int
    {
        return (int) config('system_status.thresholds.scheduler_warn_minutes');
    }

    /** @description See HeartbeatCheck::failMinutes(). */
    protected function failMinutes(): int
    {
        return (int) config('system_status.thresholds.scheduler_fail_minutes');
    }
}
