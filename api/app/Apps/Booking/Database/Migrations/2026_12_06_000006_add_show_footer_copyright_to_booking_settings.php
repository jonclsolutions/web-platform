<?php
/**
 * @file 2026_12_06_000006_add_show_footer_copyright_to_booking_settings.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_06_000006_add_show_footer_copyright_to_booking_settings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description booking_settings.show_footer_copyright - the copyright line of the footer of the
 *   public reservation pages (`footer.copyright_text` of their texts) shown; switched on the page
 *   Texty rezervací like on the texts of the website and the e-shop (UX audit 2026-12-06, C12).
 *   On by default (the footer stays as it was).
 * @dependencies 2026_12_04_000002_create_booking_settings (the table of the settings)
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
        if (Schema::hasTable('booking_settings') && !Schema::hasColumn('booking_settings', 'show_footer_copyright')) {
            Schema::table('booking_settings', function (Blueprint $table) {
                $table->boolean('show_footer_copyright')->default(true);
            });
        }
    }

    /**
     * @description Removes the column.
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasTable('booking_settings') && Schema::hasColumn('booking_settings', 'show_footer_copyright')) {
            Schema::table('booking_settings', function (Blueprint $table) {
                $table->dropColumn('show_footer_copyright');
            });
        }
    }
};
