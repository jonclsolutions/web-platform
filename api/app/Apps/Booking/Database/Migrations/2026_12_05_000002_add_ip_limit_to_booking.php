<?php
/**
 * @file 2026_12_05_000002_add_ip_limit_to_booking.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_05_000002_add_ip_limit_to_booking.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Optional limit of the public reservations per IP address of an event:
 *   - booking_events.max_active_per_ip - most future reservations from one IP address (0 = off,
 *     the default - many people may share one address: a company, a school, a mobile network);
 *   - booking_reservations.ip_hash - keyed SHA-256 (HMAC with the application key) of the IP of a
 *     public reservation, stored only while the event has the limit on, erased on its
 *     cancellation (GDPR: pseudonymised, only for the limit, never shown or exported).
 * @dependencies 2026_12_04_000003_create_booking_events, 2026_12_04_000006_create_booking_reservations
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns (each skipped when it exists).
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasColumn('booking_events', 'max_active_per_ip')) {
            Schema::table('booking_events', function (Blueprint $table) {
                $table->unsignedSmallInteger('max_active_per_ip')->default(0)->after('max_active_per_email');
            });
        }
        if (!Schema::hasColumn('booking_reservations', 'ip_hash')) {
            Schema::table('booking_reservations', function (Blueprint $table) {
                $table->char('ip_hash', 64)->nullable()->after('email');
                $table->index(['event_id', 'ip_hash']);
            });
        }
    }

    /**
     * @description Removes the columns.
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasColumn('booking_reservations', 'ip_hash')) {
            Schema::table('booking_reservations', function (Blueprint $table) {
                $table->dropIndex(['event_id', 'ip_hash']);
                $table->dropColumn('ip_hash');
            });
        }
        if (Schema::hasColumn('booking_events', 'max_active_per_ip')) {
            Schema::table('booking_events', function (Blueprint $table) {
                $table->dropColumn('max_active_per_ip');
            });
        }
    }
};
