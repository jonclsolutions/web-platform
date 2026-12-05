<?php
/**
 * @file 2026_12_05_000001_add_mail_texts_to_booking_settings.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_05_000001_add_mail_texts_to_booking_settings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Own texts of the e-mails of the reservations (booking_settings.mail_texts, audit
 *   2026-12-04 B8): key → text in the main language; a missing / empty text = the built-in one
 *   (BookingMailTexts::EDITABLE).
 * @dependencies 2026_12_04_000002_create_booking_settings
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the column (skipped when it exists).
     */
    public function up(): void
    {
        if (Schema::hasColumn('booking_settings', 'mail_texts')) {
            return;
        }
        Schema::table('booking_settings', function (Blueprint $table) {
            $table->json('mail_texts')->nullable()->after('pause_message');
        });
    }

    /**
     * @description Drops the column.
     */
    public function down(): void
    {
        if (Schema::hasColumn('booking_settings', 'mail_texts')) {
            Schema::table('booking_settings', function (Blueprint $table) {
                $table->dropColumn('mail_texts');
            });
        }
    }
};
