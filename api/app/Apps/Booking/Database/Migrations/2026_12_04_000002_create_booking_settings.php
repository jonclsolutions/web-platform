<?php
/**
 * @file 2026_12_04_000002_create_booking_settings.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_04_000002_create_booking_settings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of JS Rezervace (booking_settings, one row): the maintenance switch of the
 *   public part with its message, and the global pause - the public pages stay up, but no event
 *   takes reservations and the visitor sees the pause message.
 * @dependencies none
 */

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
        if (Schema::hasTable('booking_settings')) {
            return;
        }
        Schema::create('booking_settings', function (Blueprint $table) {
            $table->id();
            // Maintenance of the whole public part (503 of every public request).
            $table->boolean('is_booking_active')->default(true);
            $table->string('maintenance_message', 500)->nullable();
            // Global pause: pages work, no event takes reservations.
            $table->boolean('is_accepting')->default(true);
            $table->string('pause_message', 500)->nullable();
            $table->timestamps();
        });
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_settings');
    }
};
