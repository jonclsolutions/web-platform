<?php
/**
 * @file RecheckedAfterRun.php
 * @path app/Support/SystemStatus/RecheckedAfterRun.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Marks a system check whose state depends on what the run does AFTER the checks -
 *   the alert e-mails (MailCheck) or the report to the central server (ReportCheck). SystemStatus
 *   runs such a check again at that point, so the stored run tells the state after them, not the
 *   one of the previous run. Such a check must never fail (only ok / warn / skip): the e-mails of
 *   the run are decided before it runs again.
 * @dependencies SystemCheck
 */

namespace App\Support\SystemStatus;

interface RecheckedAfterRun extends SystemCheck
{
}
