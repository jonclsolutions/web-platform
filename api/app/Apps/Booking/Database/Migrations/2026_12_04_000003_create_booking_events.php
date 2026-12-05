<?php
/**
 * @file 2026_12_04_000003_create_booking_events.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_04_000003_create_booking_events.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reservation events of JS Rezervace (booking_events): what a visitor books (name,
 *   description, place), how it is reached (public with its slug / only with the link token), its
 *   state (active / paused / archived), its mode (fixed slots / free start with a length of stay),
 *   the capacity (in reservations or in persons), the window of booking, the cancelling by the
 *   visitor, the limit of active reservations per e-mail, the fields of the form and the text
 *   added to the confirmation e-mail.
 * @note Times of the rules are in the zone of the installation (AppTime::displayZone()); the
 *   reservations store UTC.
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
        if (Schema::hasTable('booking_events')) {
            return;
        }
        Schema::create('booking_events', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('location', 255)->nullable();
            // Address of a public event (/booking/{slug}) and of every event (/booking/link/{token}).
            $table->string('slug', 80)->unique();
            $table->char('link_token', 32)->unique();
            $table->string('visibility', 16)->default('public');      // public | link
            $table->string('status', 16)->default('active');          // active | paused | archived
            $table->string('pause_message', 500)->nullable();
            $table->string('mode', 16)->default('slots');             // slots | duration
            $table->unsignedSmallInteger('capacity')->default(1);
            $table->string('capacity_unit', 16)->default('reservations'); // reservations | persons
            $table->unsignedSmallInteger('max_persons')->nullable();   // persons: most per reservation
            $table->unsignedSmallInteger('slot_step_minutes')->nullable(); // duration: step of the starts
            $table->json('durations')->nullable();                     // duration: offered lengths (minutes)
            $table->unsignedInteger('min_notice_minutes')->default(60);
            $table->unsignedSmallInteger('max_days_ahead')->default(60);
            $table->boolean('allow_client_cancel')->default(true);
            $table->unsignedInteger('cancel_notice_minutes')->default(1440);
            $table->unsignedSmallInteger('max_active_per_email')->default(2);
            $table->string('field_phone', 16)->default('optional');    // required | optional | hidden
            $table->string('field_note', 16)->default('optional');
            $table->boolean('note_health_warning')->default(false);
            $table->text('confirmation_note')->nullable();
            \App\Support\Audit\Authorship::columns($table);
            $table->timestamps();
            $table->index(['status', 'visibility']);
        });
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_events');
    }
};
