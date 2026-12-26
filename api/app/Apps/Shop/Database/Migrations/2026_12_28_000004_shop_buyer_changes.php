<?php

/**
 * @file 2026_12_28_000004_shop_buyer_changes.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_28_000004_shop_buyer_changes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description What the buyer changed on the page of the order: when he canceled it, and when he chose another payment (the time to pay
 *   online runs from then).
 * @dependencies shop_orders
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Adds the columns. @return void */
    public function up(): void
    {
        if (Schema::hasColumn('shop_orders', 'canceled_by_buyer_at')) {
            return;
        }
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dateTime('canceled_by_buyer_at')->nullable()->comment('When the buyer canceled the order on its page');
            $table->dateTime('payment_method_changed_at')->nullable()->comment('When the buyer chose another payment');
        });
    }

    /** @description Drops the columns. @return void */
    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['canceled_by_buyer_at', 'payment_method_changed_at']));
    }
};
