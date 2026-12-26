<?php

/**
 * @file 2026_12_24_000012_shop_order_series.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000012_shop_order_series.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Series of the order numbers (two customers at the same moment never get the same number) and the key of one
 *   purchase (the same purchase sent twice is one order).
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table and the column. The series of a month starts from its last order (ShopOrder::generateOrderNumber()).
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_number_series', function (Blueprint $table) {
            $table->string('name', 20)->primary()->comment('Month of the orders, YYYYMM');
            $table->unsignedInteger('value')->comment('Last number given');
        });
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->uuid('checkout_key')->nullable()->unique()->comment('Key of the purchase from the browser');
        });
    }

    /**
     * @description Removes both; the numbers of the orders stay.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropUnique(['checkout_key']);
            $table->dropColumn('checkout_key');
        });
        Schema::dropIfExists('shop_number_series');
    }
};
