<?php

/**
 * @file 2026_12_24_000007_shop_order_returns.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000007_shop_order_returns.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Returns of goods by pieces: how many pieces of a line came back to the stock and how many were
 *   written off, and the deadline of unpaid online payments (hours).
 * @note Canceled and returned orders gave all their pieces back so far. The deadline applies only to orders placed
 *   since this migration - nothing older is cancelled at once.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns and fills them for the orders that gave their pieces back.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_order_items', function (Blueprint $table) {
            $table->unsignedInteger('restocked_quantity')->default(0)->after('quantity')->comment('Pieces that came back to the stock');
            $table->unsignedInteger('discarded_quantity')->default(0)->after('restocked_quantity')->comment('Returned pieces that were written off');
        });
        DB::table('shop_order_items')->whereIn('order_id', DB::table('shop_orders')->select('id')->whereIn('status', ['canceled', 'returned']))
            ->update(['restocked_quantity' => DB::raw('quantity')]);

        Schema::table('shop_site_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('unpaid_online_hours')->default(24)->after('unpaid_orders_from')->comment('Cancellation of an unpaid online payment after N hours (0 = off)');
            $table->dateTime('unpaid_online_from')->nullable()->after('unpaid_online_hours')->comment('Only orders placed since then are cancelled');
        });
        DB::table('shop_site_settings')->update(['unpaid_online_from' => now()]);
    }

    /**
     * @description Removes the columns.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->dropColumn(['restocked_quantity', 'discarded_quantity']));
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn(['unpaid_online_hours', 'unpaid_online_from']));
    }
};
