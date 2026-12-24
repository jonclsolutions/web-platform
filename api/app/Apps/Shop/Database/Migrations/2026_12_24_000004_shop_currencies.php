<?php

/**
 * @file 2026_12_24_000004_shop_currencies.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000004_shop_currencies.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description More currencies in the e-shop (decision of 24 December 2026: several currencies, prices entered
 *   by hand): the shown currencies and the default one in the settings, prices in the other
 *   currencies next to the EUR ones, the currency of an order and the spent sums of a customer by currency.
 * @note Existing orders and prices are in EUR; only EUR is shown until the administrator ticks another one.
 *   A SEPA transfer is only for EUR.
 * @dependencies shop_site_settings, shop_product_prices, shop_shipping_methods, shop_payment_methods, shop_coupons, shop_orders, shop_customers
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Tables with prices in the other currencies. */
    private const PRICED = ['shop_product_prices', 'shop_shipping_methods', 'shop_payment_methods', 'shop_coupons'];

    /**
     * @description Adds the columns.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasColumn('shop_orders', 'currency')) {
            return;
        }
        Schema::table('shop_site_settings', function (Blueprint $table) {
            $table->json('currencies')->nullable()->comment('Currencies the customers may choose, NULL = EUR');
            $table->char('default_currency', 3)->default('EUR');
        });
        foreach (self::PRICED as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->json('currency_prices')->nullable()->comment('Prices in the other currencies, by currency code'));
        }
        Schema::table('shop_payment_methods', fn (Blueprint $table) => $table->json('currencies')->nullable()->comment('Currencies the method can be used for, NULL = all'));
        Schema::table('shop_orders', fn (Blueprint $table) => $table->char('currency', 3)->default('EUR')->comment('Currency of all amounts of the order'));
        Schema::table('shop_customers', fn (Blueprint $table) => $table->json('spent_by_currency')->nullable()->comment('Spent sums by currency; total_spent = EUR'));
        DB::table('shop_payment_methods')->where('code', 'bank_transfer_sepa')->update(['currencies' => json_encode(['EUR'])]);
    }

    /**
     * @description Drops the columns.
     * @return void
     */
    public function down(): void
    {
        if (!Schema::hasColumn('shop_orders', 'currency')) {
            return;
        }
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn(['currencies', 'default_currency']));
        foreach (self::PRICED as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('currency_prices'));
        }
        Schema::table('shop_payment_methods', fn (Blueprint $table) => $table->dropColumn('currencies'));
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn('currency'));
        Schema::table('shop_customers', fn (Blueprint $table) => $table->dropColumn('spent_by_currency'));
    }
};
