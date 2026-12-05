<?php
/**
 * @file 2026_12_05_000005_booking_english_page_titles.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_05_000005_booking_english_page_titles.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The English browser tab titles of the reservation pages say "booking" like the
 *   texts of the pages ("Bookings", "All bookings", "Your booking is confirmed") - not
 *   "reservation". Only a title still at its first default is changed; a title edited in
 *   Texty rezervací → Názvy stránek stays.
 * @dependencies BookingBaseDataSeeder (data/page_titles.php - the same new defaults)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @description page_key => [first default, new default] of the English title. */
    private const TITLES = [
        'list'        => ['Reservations | Company name', 'Bookings | Company name'],
        'cancel'      => ['Cancel a reservation | Company name', 'Cancel a booking | Company name'],
        'maintenance' => ['Reservations under maintenance | Company name', 'Bookings under maintenance | Company name'],
    ];

    /**
     * @description The new English titles (only where the first default is unchanged).
     * @return void
     */
    public function up(): void
    {
        $this->replace(0, 1);
    }

    /**
     * @description The first English titles back (only where the new default is unchanged).
     * @return void
     */
    public function down(): void
    {
        $this->replace(1, 0);
    }

    /**
     * @description Replaces the English title of the rows whose title is still the `from` default.
     * @param int $from Index of the expected title in TITLES.
     * @param int $to Index of the new title in TITLES.
     * @return void
     */
    private function replace(int $from, int $to): void
    {
        $rows = DB::table('legal_page_titles')->where('area', 'booking')->whereIn('page_key', array_keys(self::TITLES))->get(['id', 'page_key', 'title_i18n']);
        foreach ($rows as $row) {
            $titles = json_decode((string) $row->title_i18n, true);
            if (!is_array($titles) || ($titles['en'] ?? null) !== self::TITLES[$row->page_key][$from]) {
                continue;
            }
            $titles['en'] = self::TITLES[$row->page_key][$to];
            DB::table('legal_page_titles')->where('id', $row->id)->update(['title_i18n' => json_encode($titles, JSON_UNESCAPED_UNICODE)]);
        }
    }
};
