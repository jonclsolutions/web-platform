<?php
/**
 * @file JsServersLog.php
 * @path app/Apps/JsServers/Models/JsServersLog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the application "JS Servery" (js_servers_logs) - written by
 *   LogsActivity in its controllers, read by JsServersLogController.
 * @dependencies AuditLog (columns, casts, author).
 */

namespace App\Apps\JsServers\Models;

use App\Models\Core\AuditLog;

final class JsServersLog extends AuditLog
{
    /** @var string Table of the log. */
    protected $table = 'js_servers_logs';
}
