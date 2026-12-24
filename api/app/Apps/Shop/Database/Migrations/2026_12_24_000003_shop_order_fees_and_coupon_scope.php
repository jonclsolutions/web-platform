<?php

/**
 * @file 2026_12_24_000003_shop_order_fees_and_coupon_scope.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000003_shop_order_fees_and_coupon_scope.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The price of an order is complete (shop audit 2026-12-24, N-07 - N-09, O-11, D-03): the
 *   fee of the payment (cash on delivery) and the chosen pickup point are stored with the order,
 *   a coupon knows the products / categories it applies to and the order keeps that scope as it
 *   was at the time of the sale.
 * @note A fee of a card, a wallet or a transfer is set to 0 - it was never charged and the law forbids
 *   it (§ 254 of the Czech Payment System Act).
 * @dependencies shop_orders, shop_coupons, shop_payment_methods, ShopOrderEmailTemplate::completeDefaults()
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns.
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasColumn('shop_orders', 'payment_fee')) {
            Schema::table('shop_orders', function (Blueprint $table) {
                $table->decimal('payment_fee', 10, 2)->default(0)->after('shipping_amount')->comment('Fee of the payment (cash on delivery) with VAT');
                $table->string('pickup_point', 255)->nullable()->after('shipping_country')->comment('Pickup point of the carrier chosen by the buyer');
                $table->json('discount_scope')->nullable()->after('discount_value')->comment('Goods of the discount at the time of the sale, NULL = all');
            });
        }
        if (!Schema::hasColumn('shop_coupons', 'target_ids')) {
            Schema::table('shop_coupons', function (Blueprint $table) {
                $table->json('target_ids')->nullable()->after('applies_to')->comment('IDs of the products / categories of applies_to');
            });
        }
        // Czech texts of the new rows of the order e-mail (fee, pickup point).
        $settings = Schema::hasTable('shop_site_settings') ? ShopSiteSetting::query()->first() : null;
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
        DB::table('shop_payment_methods')->whereNotIn('code', ['cash_on_delivery', 'cash'])->where('price', '>', 0)->update(['price' => 0]);
    }

    /**
     * @description Drops the columns (the fees set to 0 stay).
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasColumn('shop_orders', 'payment_fee')) {
            Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['payment_fee', 'pickup_point', 'discount_scope']));
        }
        if (Schema::hasColumn('shop_coupons', 'target_ids')) {
            Schema::table('shop_coupons', fn (Blueprint $table) => $table->dropColumn('target_ids'));
        }
    }
};
