<?php
/**
 * @file 2026_12_04_000005_create_booking_exceptions.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_04_000005_create_booking_exceptions.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Exceptions of a reservation event on one date (booking_exceptions): closed that day,
 *   or other times of that day (`rules`: the same shape as the weekly rules without the weekday) -
 *   holidays, a shorter day, an extra Saturday.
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
        if (Schema::hasTable('booking_exceptions')) {
            return;
        }
        Schema::create('booking_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('booking_events')->cascadeOnDelete();
            $table->date('date');
            $table->boolean('closed')->default(true);
            $table->json('rules')->nullable();
            $table->string('note', 160)->nullable();
            $table->unique(['event_id', 'date']);
        });
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_exceptions');
    }
};
