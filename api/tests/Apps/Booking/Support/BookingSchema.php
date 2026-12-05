<?php
/**
 * @file BookingSchema.php
 * @path api/tests/Apps/Booking/Support/BookingSchema.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test tables of JS Rezervace (SQLite in-memory, TestSchema::create()). The migrations
 *   of the application are plain schema builder code, so they run here as they are - the test
 *   tables can never drift from the production ones.
 * @dependencies The migrations of app/Apps/Booking/Database/Migrations.
 */

namespace Tests\Apps\Booking\Support;

/**
 * @description Creates the tables of the reservations by their migrations (in their order).
 */
final class BookingSchema
{
    /**
     * @description Runs up() of every migration of the application.
     * @return void
     */
    public static function create(): void
    {
        $files = glob(base_path('app/Apps/Booking/Database/Migrations/*.php')) ?: [];
        sort($files);
        foreach ($files as $file) {
            (require $file)->up();
        }
    }
}
