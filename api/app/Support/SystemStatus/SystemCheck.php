<?php
/**
 * @file SystemCheck.php
 * @path app/Support/SystemStatus/SystemCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One check of the system status (config system_status.checks; run by
 *   SystemStatus::run()). A check measures one thing of the running installation and answers a
 *   CheckResult - it must not change data, must finish within a few seconds and must catch the
 *   errors it expects (an unreachable service is a `fail` result, not an exception). An
 *   unexpected exception is caught by SystemStatus (result `fail` / `crashed`).
 * @dependencies CheckResult
 */

namespace App\Support\SystemStatus;

interface SystemCheck
{
    /**
     * @description Key of the check: lower snake case, unique, never changed once released (the
     *   stored runs, the texts of the page and the e-mails use it).
     * @return string
     */
    public function key(): string;

    /**
     * @description Runs the check.
     * @return CheckResult
     */
    public function run(): CheckResult;
}
