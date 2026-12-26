<?php

/**
 * @file 2026_12_28_000005_shop_cash_rounding_and_unit_price.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_28_000005_shop_cash_rounding_and_unit_price.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Cash in CZK rounded to whole crowns (the difference is an amount of its own on the order) and the contents of a package, from which the
 *   price of a unit is counted. The label of the rounding is added to the texts of the e-mails.
 * @dependencies shop_orders, shop_payment_methods, shop_products, shop_product_variants, ShopOrderEmailTemplate
 */

use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Adds the columns; cash in the store is rounded, cash on delivery only when the shop says so (a courier often takes a card). @return void */
    public function up(): void
    {
        if (!Schema::hasColumn('shop_orders', 'rounding_amount')) {
            Schema::table('shop_orders', fn (Blueprint $table) => $table->decimal('rounding_amount', 10, 2)->default(0)->comment('Rounding of cash, a part of final_amount'));
            Schema::table('shop_payment_methods', fn (Blueprint $table) => $table->boolean('rounds_cash')->default(false)->comment('Cash in CZK is rounded to whole crowns'));
            DB::table('shop_payment_methods')->where('code', ShopPaymentMethod::CASH)->update(['rounds_cash' => true]);
            Schema::table('shop_products', function (Blueprint $table) {
                $table->string('unit_code', 6)->nullable()->comment('Unit the price is told for (UnitPrice)');
                $table->decimal('unit_quantity', 12, 3)->nullable()->comment('Contents of a package');
            });
            Schema::table('shop_product_variants', fn (Blueprint $table) => $table->decimal('unit_quantity', 12, 3)->nullable()->comment('Contents of a package, null = as the product'));
        }
        $settings = ShopSiteSetting::query()->first();
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
    }

    /** @description Drops the columns; an unused text of the e-mails is harmless. @return void */
    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn('rounding_amount'));
        Schema::table('shop_payment_methods', fn (Blueprint $table) => $table->dropColumn('rounds_cash'));
        Schema::table('shop_products', fn (Blueprint $table) => $table->dropColumn(['unit_code', 'unit_quantity']));
        Schema::table('shop_product_variants', fn (Blueprint $table) => $table->dropColumn('unit_quantity'));
    }
};
