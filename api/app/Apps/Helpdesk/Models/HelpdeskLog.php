<?php
/**
 * @file HelpdeskLog.php
 * @path app/Apps/Helpdesk/Models/HelpdeskLog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the application "Helpdesk" (helpdesk_logs) - written by
 *   LogsActivity in its controllers, read by HelpdeskLogController.
 * @dependencies AuditLog (columns, casts, author).
 */

namespace App\Apps\Helpdesk\Models;

use App\Models\Core\AuditLog;

final class HelpdeskLog extends AuditLog
{
    /** @var string Table of the log. */
    protected $table = 'helpdesk_logs';
}
