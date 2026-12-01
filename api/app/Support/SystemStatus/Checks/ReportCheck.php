<?php
/**
 * @file ReportCheck.php
 * @path app/Support/SystemStatus/Checks/ReportCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System check `report`: the reports of this server reach the central installation
 *   (StatusReporter, JS Servery on jonclsolutions.com). Not set up (STATUS_REPORT_* empty) = skip
 *   `not_configured`; a wrong setting = warn `misconfigured` (nothing is sent); the last delivered
 *   report younger than `stale_after_minutes` = ok, older = warn `not_delivered`, none yet = warn
 *   `never`. It runs again after the report of the run is sent (RecheckedAfterRun), so the stored
 *   run tells whether its own report got through.
 * @note Values: `minutes`, `problem` (missing / not_https / invalid_id / invalid_key) - never the
 *   address, the id or the key.
 * @dependencies StatusReporter, SystemHeartbeat, config system_status.stale_after_minutes
 */

namespace App\Support\SystemStatus\Checks;

use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\RecheckedAfterRun;
use App\Support\SystemStatus\StatusReporter;
use App\Support\SystemStatus\SystemHeartbeat;

class ReportCheck implements RecheckedAfterRun
{
    /** @description See SystemCheck::key(). */
    public function key(): string
    {
        return 'report';
    }

    /** @description See SystemCheck::run(). */
    public function run(): CheckResult
    {
        if (!StatusReporter::configured()) {
            return CheckResult::skip('not_configured');
        }
        if (($problem = StatusReporter::problem()) !== null) {
            return CheckResult::warn('misconfigured', ['problem' => $problem]);
        }

        try {
            $age = SystemHeartbeat::ageMinutes(StatusReporter::BEAT);
        } catch (\Throwable) {
            $age = null;
        }
        if ($age === null) {
            return CheckResult::warn('never');
        }

        return $age > (int) config('system_status.stale_after_minutes')
            ? CheckResult::warn('not_delivered', ['minutes' => $age])
            : CheckResult::ok('ok', ['minutes' => $age]);
    }
}
