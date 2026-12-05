<?php
/**
 * @file 2026_12_05_000004_add_anonymized_at_to_booking_reservations.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_05_000004_add_anonymized_at_to_booking_reservations.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description booking_reservations.anonymized_at - when the retention (BookingRetentionSource,
 *   period "Rezervace" of Core → Právní dokumenty, 12 months after the reservation by default)
 *   erased the personal data of the reservation; the row stays (event, time, persons, state) for
 *   the numbers of the event. Indexed together with ends_at - the retention looks for ended
 *   reservations not anonymised yet.
 * @dependencies 2026_12_04_000006_create_booking_reservations
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the column (skipped when it exists).
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasColumn('booking_reservations', 'anonymized_at')) {
            Schema::table('booking_reservations', function (Blueprint $table) {
                $table->dateTime('anonymized_at')->nullable()->after('privacy_policy_version_id');
                $table->index(['anonymized_at', 'ends_at']);
            });
        }
    }

    /**
     * @description Removes the column.
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasColumn('booking_reservations', 'anonymized_at')) {
            Schema::table('booking_reservations', function (Blueprint $table) {
                $table->dropIndex(['anonymized_at', 'ends_at']);
                $table->dropColumn('anonymized_at');
            });
        }
    }
};
