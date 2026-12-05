<?php
/**
 * @file 2026_12_04_000004_create_booking_rules.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_04_000004_create_booking_rules.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Weekly rules of a reservation event (booking_rules): in the mode `slots` one slot
 *   (weekday, start, length in minutes), in the mode `duration` one interval of the opening hours
 *   (weekday, from, to). Times in the zone of the installation.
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
        if (Schema::hasTable('booking_rules')) {
            return;
        }
        Schema::create('booking_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('booking_events')->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');                  // 1 = Monday … 7 = Sunday (ISO)
            $table->char('start_time', 5);                           // HH:MM
            $table->char('end_time', 5)->nullable();                 // duration: end of the interval
            $table->unsignedSmallInteger('duration_minutes')->nullable(); // slots: length of the slot
            $table->index(['event_id', 'weekday']);
        });
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_rules');
    }
};
