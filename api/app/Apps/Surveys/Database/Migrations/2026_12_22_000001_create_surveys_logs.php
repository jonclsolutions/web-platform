<?php
/**
 * @file 2026_12_22_000001_create_surveys_logs.php
 * @path app/Apps/Surveys/Database/Migrations/2026_12_22_000001_create_surveys_logs.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The audit log of JS Dotazníky (surveys_logs) - the shared columns of every log of
 *   the platform (AuditLogSchema).
 * @dependencies AuditLogSchema
 */

use App\Support\Database\AuditLogSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Creates the table (skipped when it exists). */
    public function up(): void
    {
        if (Schema::hasTable('surveys_logs')) {
            return;
        }
        Schema::create('surveys_logs', fn (Blueprint $table) => AuditLogSchema::columns($table, 'surveys_logs'));
    }

    /** @description Drops the table. */
    public function down(): void
    {
        Schema::dropIfExists('surveys_logs');
    }
};
