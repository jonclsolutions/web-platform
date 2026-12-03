<?php
/**
 * @file 2026_12_03_000002_add_request_id_to_js_servers_logs.php
 * @path api/app/Apps/JsServers/Database/Migrations/2026_12_03_000002_add_request_id_to_js_servers_logs.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The id of the request / queued job on every row of the audit log `js_servers_logs`
 *   (issue #82): the history of a record links its entries to their log rows by it
 *   (AuditLogSchema::requestId()). Older rows stay without it.
 * @dependencies AuditLogSchema
 */

use App\Support\Database\AuditLogSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * @description Adds the column with its index.
     * @return void
     */
    public function up(): void
    {
        AuditLogSchema::addRequestId('js_servers_logs');
    }

    /**
     * @description Removes it again.
     * @return void
     */
    public function down(): void
    {
        AuditLogSchema::dropRequestId('js_servers_logs');
    }
};
