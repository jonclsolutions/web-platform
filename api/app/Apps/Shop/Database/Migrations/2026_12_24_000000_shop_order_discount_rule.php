<?php

/**
 * @file 2026_12_24_000000_shop_order_discount_rule.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000000_shop_order_discount_rule.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The discount rule of an order as it was at the time of the sale (percent / fixed and
 *   its value). A coupon changed, used up or deleted later must not change the price of an order
 *   that already exists (shop audit 2026-12-24, O-01, O-02).
 * @note Existing orders keep the columns empty; ShopOrder::discountFor() then keeps their stored
 *   discount, unless the coupon still gives exactly the same one.
 * @dependencies ShopOrder, OrderTotals.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasColumn('shop_orders', 'discount_type')) {
            return;
        }
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->string('discount_type', 10)->nullable()->after('discount_amount')->comment('percent / fixed at the time of the sale');
            $table->decimal('discount_value', 10, 2)->nullable()->after('discount_type')->comment('Percent or EUR at the time of the sale');
        });
    }

    /**
     * @description Drops the columns.
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasColumn('shop_orders', 'discount_type')) {
            Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['discount_type', 'discount_value']));
        }
    }
};
