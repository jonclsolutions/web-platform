<?php
/**
 * @file 2026_12_04_000006_create_booking_reservations.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_04_000006_create_booking_reservations.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reservations of JS Rezervace (booking_reservations): the event, the start and end
 *   (UTC), the number of persons, the contact of the visitor (name, e-mail, phone, note), the state
 *   (confirmed / attended / no_show / cancelled_client / cancelled_admin), where it came from
 *   (public form / administration), the hash of the cancel link token, the cancellation, the
 *   internal note of the administration and the proof of the privacy notice (time, version).
 * @note Personal data (GDPR): deleted by the retention `booking_reservations` (edit-legal).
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
        if (Schema::hasTable('booking_reservations')) {
            return;
        }
        Schema::create('booking_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('booking_events')->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedSmallInteger('persons')->default(1);
            $table->string('name', 160);
            $table->string('email', 190);
            $table->string('phone', 40)->nullable();
            $table->text('note')->nullable();
            $table->string('status', 20)->default('confirmed');
            $table->string('source', 10)->default('public');          // public | admin
            $table->char('cancel_token_hash', 64)->nullable()->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->text('admin_note')->nullable();
            $table->dateTime('consent_at')->nullable();
            $table->unsignedBigInteger('privacy_policy_version_id')->nullable();
            \App\Support\Audit\Authorship::columns($table);
            $table->timestamps();
            $table->index(['event_id', 'starts_at']);
            $table->index(['event_id', 'email', 'status']);
            $table->index(['status', 'starts_at']);
            $table->index('ends_at');
        });
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_reservations');
    }
};
