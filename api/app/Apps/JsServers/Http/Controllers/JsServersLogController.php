<?php
/**
 * @file JsServersLogController.php
 * @path app/Apps/JsServers/Http/Controllers/JsServersLogController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Read access to the audit log of the application "JS Servery" (js_servers_logs).
 *   The endpoints are shared by AuditLogController; this class only names the model.
 * @dependencies
 * - App\Http\Controllers\Api\AuditLogController: index / show.
 */

namespace App\Apps\JsServers\Http\Controllers;

use App\Apps\JsServers\Models\JsServersLog;
use App\Http\Controllers\Api\AuditLogController;

class JsServersLogController extends AuditLogController
{
    /** @description Model of js_servers_logs. */
    protected function model(): string
    {
        return JsServersLog::class;
    }
}
