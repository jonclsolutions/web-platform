<?php
/**
 * @file 2026_12_01_000000_create_js_servers_logs.php
 * @path app/Apps/JsServers/Database/Migrations/2026_12_01_000000_create_js_servers_logs.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the application "JS Servery" (js_servers_logs, the shape of every
 *   audit log - AuditLogSchema). The application has no permissions (sysadmin only).
 * @dependencies users
 */

use App\Support\Database\AuditLogSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the log table.
     */
    public function up(): void
    {
        Schema::create('js_servers_logs', fn (Blueprint $table) => AuditLogSchema::columns($table, 'js_servers_logs'));
    }

    /**
     * @description Drops the log table.
     */
    public function down(): void
    {
        Schema::dropIfExists('js_servers_logs');
    }
};
