<?php
/**
 * @file 2026_12_27_000000_create_helpdesk_logs.php
 * @path app/Apps/Helpdesk/Database/Migrations/2026_12_27_000000_create_helpdesk_logs.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the application "Helpdesk" (helpdesk_logs, the shape of every
 *   audit log - AuditLogSchema). Its permissions are base data (HelpdeskBaseDataSeeder).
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
        Schema::create('helpdesk_logs', fn (Blueprint $table) => AuditLogSchema::columns($table, 'helpdesk_logs'));
    }

    /**
     * @description Drops the log table.
     */
    public function down(): void
    {
        Schema::dropIfExists('helpdesk_logs');
    }
};
