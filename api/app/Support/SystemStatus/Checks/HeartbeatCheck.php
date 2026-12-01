<?php
/**
 * @file HeartbeatCheck.php
 * @path app/Support/SystemStatus/Checks/HeartbeatCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Base of the checks of a background process by its last sign of life
 *   (SystemHeartbeat): never seen = fail `no_heartbeat`, older than the fail limit = fail
 *   `stopped`, older than the warn limit = warn `late`, else ok. The subclass names the beat and
 *   its limits.
 * @note Values: `minutes` (age of the beat).
 * @dependencies SystemHeartbeat
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\SystemCheck;
use App\Support\SystemStatus\SystemHeartbeat;

abstract class HeartbeatCheck implements SystemCheck
{
    /**
     * @description Name of the beat (SystemHeartbeat::QUEUE / SCHEDULER).
     * @return string
     */
    abstract protected function beat(): string;

    /**
     * @description Age (minutes) above which the process is late.
     * @return int
     */
    abstract protected function warnMinutes(): int;

    /**
     * @description Age (minutes) above which the process is considered stopped.
     * @return int
     */
    abstract protected function failMinutes(): int;

    /**
     * @description Result by the age of the beat (see the class description).
     * @param array<string, int|float|bool|string> $values Extra values of the subclass.
     * @return CheckResult
     */
    protected function byAge(array $values = []): CheckResult
    {
        try {
            $age = SystemHeartbeat::ageMinutes($this->beat());
        } catch (\Throwable) {
            return CheckResult::fail('unreadable', $values);
        }
        if ($age === null) {
            return CheckResult::fail('no_heartbeat', $values);
        }
        $values = ['minutes' => $age] + $values;
        if ($age > $this->failMinutes()) {
            return CheckResult::fail('stopped', $values);
        }

        return $age > $this->warnMinutes() ? CheckResult::warn('late', $values) : CheckResult::ok('ok', $values);
    }
}
