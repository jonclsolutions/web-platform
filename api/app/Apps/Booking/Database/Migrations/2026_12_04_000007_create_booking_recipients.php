<?php
/**
 * @file 2026_12_04_000007_create_booking_recipients.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_04_000007_create_booking_recipients.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Accounts that want an e-mail about every new reservation (booking_recipients) -
 *   each user switches it on for himself (off by default); the row is removed with the account.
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
        if (Schema::hasTable('booking_recipients')) {
            return;
        }
        Schema::create('booking_recipients', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->unique();
            $table->foreign('user_id', 'fk_booking_recipients_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_recipients');
    }
};
