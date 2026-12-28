<?php
/**
 * @file HelpdeskLogController.php
 * @path app/Apps/Helpdesk/Http/Controllers/HelpdeskLogController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Read access to the audit log of the application "Helpdesk" (helpdesk_logs).
 *   The endpoints are shared by AuditLogController; this class only names the model.
 * @dependencies
 * - App\Http\Controllers\Api\AuditLogController: index / show.
 */

namespace App\Apps\Helpdesk\Http\Controllers;

use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Http\Controllers\Api\AuditLogController;

class HelpdeskLogController extends AuditLogController
{
    /** @description Model of helpdesk_logs. */
    protected function model(): string
    {
        return HelpdeskLog::class;
    }
}
