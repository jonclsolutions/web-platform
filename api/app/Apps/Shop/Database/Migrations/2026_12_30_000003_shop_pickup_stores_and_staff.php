<?php

/**
 * @file 2026_12_30_000003_shop_pickup_stores_and_staff.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_30_000003_shop_pickup_stores_and_staff.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The store a customer picks an order up in, and the accounts that take care only of some warehouses.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the store to the orders and the table of the accounts.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->unsignedInteger('pickup_warehouse_id')->nullable()->after('pickup_point')->comment('Store the goods are picked up in; its name and address stay in pickup_point');
            $table->foreign('pickup_warehouse_id')->references('id')->on('shop_warehouses')->restrictOnDelete();
        });
        Schema::create('shop_warehouse_users', function (Blueprint $table) {
            $table->unsignedInteger('warehouse_id');
            $table->unsignedInteger('user_id')->comment('The account sees only the warehouses it is in; an account in none sees all');
            $table->primary(['warehouse_id', 'user_id']);
            $table->foreign('warehouse_id')->references('id')->on('shop_warehouses')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    /**
     * @description Removes both; the text of the pickup place stays in the orders.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_warehouse_users');
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropForeign(['pickup_warehouse_id']);
            $table->dropColumn('pickup_warehouse_id');
        });
    }
};
