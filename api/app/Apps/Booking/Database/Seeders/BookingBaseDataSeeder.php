<?php
/**
 * @file BookingBaseDataSeeder.php
 * @path api/app/Apps/Booking/Database/Seeders/BookingBaseDataSeeder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Base data of JS Rezervace (BookingApp::baseDataSeeders()): its permission keys, the
 *   browser titles of its public pages and the settings row - only what is missing is added, the
 *   texts edited in the admin stay.
 * @dependencies ModuleBaseDataSeeder, BookingSetting.
 */

namespace App\Apps\Booking\Database\Seeders;

use App\Apps\Booking\Models\BookingSetting;
use Database\Seeders\ModuleBaseDataSeeder;
use Illuminate\Support\Facades\DB;

class BookingBaseDataSeeder extends ModuleBaseDataSeeder
{
    /** @description See ModuleBaseDataSeeder::moduleDir(). */
    protected static function moduleDir(): string
    {
        return __DIR__;
    }

    /**
     * @description Adds the missing permissions, page titles and the settings row.
     * @return void
     */
    public function run(): void
    {
        DB::transaction(function () {
            self::addPermissions(self::permissions());
            self::addPageTitles(self::data('page_titles'));
            if (!BookingSetting::query()->exists()) {
                BookingSetting::create(self::data('booking_settings'));
            }
        });
    }
}
