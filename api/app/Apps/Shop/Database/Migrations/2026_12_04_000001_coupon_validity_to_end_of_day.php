<?php
/**
 * @file 2026_12_04_000001_coupon_validity_to_end_of_day.php
 * @path api/app/Apps/Shop/Database/Migrations/2026_12_04_000001_coupon_validity_to_end_of_day.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Platí do 31. 12." of a coupon now means the whole last day (23:59:59 of the
 *   installation, ShopCoupon::validUntil(), audit 2026-12-03 U5). The coupons saved before ended at
 *   00:00 of their last day - typed as a day in the form - and move to 23:59:59 of that day. A
 *   coupon ending at another time (set by hand or by the API) keeps it.
 * @note Runs after 2026_12_04_000000_times_to_utc (the times are UTC already). down() moves the
 *   ends at 23:59:59 back to 00:00.
 * @dependencies AppTime (the zone of the installation), shop_coupons.
 */

use App\Support\Time\AppTime;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description 00:00 of the last day → 23:59:59 of that day.
     * @return void
     */
    public function up(): void
    {
        $this->move('00:00:00', fn (Carbon $local) => $local->endOfDay()->startOfSecond());
    }

    /**
     * @description 23:59:59 of the last day → 00:00 of that day.
     * @return void
     */
    public function down(): void
    {
        $this->move('23:59:59', fn (Carbon $local) => $local->startOfDay());
    }

    /**
     * @description Moves the ends of validity at the given time of the installation.
     * @param string $time Local time of the ends to move ("H:i:s").
     * @param callable(Carbon): Carbon $to The new local time.
     * @return void
     */
    private function move(string $time, callable $to): void
    {
        if (!Schema::hasTable('shop_coupons')) {
            return;
        }
        $zone = AppTime::displayZone();
        DB::table('shop_coupons')->whereNotNull('valid_until')->orderBy('id')->select(['id', 'valid_until'])
            ->chunkById(500, function ($coupons) use ($zone, $time, $to) {
                foreach ($coupons as $coupon) {
                    $local = Carbon::parse((string) $coupon->valid_until, 'UTC')->setTimezone($zone);
                    if ($local->format('H:i:s') === $time) {
                        DB::table('shop_coupons')->where('id', $coupon->id)
                            ->update(['valid_until' => $to($local)->utc()->format('Y-m-d H:i:s')]);
                    }
                }
            });
    }
};
