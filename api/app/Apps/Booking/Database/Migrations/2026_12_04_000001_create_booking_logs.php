<?php
/**
 * @file 2026_12_04_000001_create_booking_logs.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_04_000001_create_booking_logs.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The audit log of JS Rezervace (booking_logs) - the same columns as every log of the
 *   platform (AuditLogSchema): who did what with the events, the reservations and the settings.
 * @dependencies none
 */

use App\Support\Database\AuditLogSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table (skipped when it exists).
     */
    public function up(): void
    {
        if (Schema::hasTable('booking_logs')) {
            return;
        }
        Schema::create('booking_logs', fn (Blueprint $table) => AuditLogSchema::columns($table, 'booking_logs'));
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_logs');
    }
};
