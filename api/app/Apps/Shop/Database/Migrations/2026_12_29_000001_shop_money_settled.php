<?php

/**
 * @file 2026_12_29_000001_shop_money_settled.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_29_000001_shop_money_settled.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description When the shop closed the money of a canceled or returned order of which it keeps a part. Unpaid orders that ended do not wait for a
 *   payment any more, and lines sold before a product got its variants belong to the first of them, so that their pieces have where to return.
 * @dependencies shop_orders, shop_order_items, shop_purchase_order_items, shop_product_variants
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Adds the column and repairs the rows. @return void */
    public function up(): void
    {
        if (Schema::hasColumn('shop_orders', 'money_settled_at')) {
            return;
        }
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dateTime('money_settled_at')->nullable()->comment('When the shop closed the money of a canceled or returned order');
        });
        DB::table('shop_orders')->whereIn('status', ['canceled', 'returned'])->whereIn('payment_status', ['pending', 'failed', 'cod'])->update(['payment_status' => 'unpaid']);

        $variants = DB::table('shop_product_variants')->whereNull('deleted_at')->groupBy('product_id')->selectRaw('product_id, MIN(id) AS variant_id')->pluck('variant_id', 'product_id');
        foreach ($variants as $product => $variant) {
            DB::table('shop_order_items')->where('product_id', $product)->whereNull('product_variant_id')->update(['product_variant_id' => $variant]);
            DB::table('shop_purchase_order_items')->where('product_id', $product)->whereNull('variant_id')->update(['variant_id' => $variant]);
        }
    }

    /** @description Drops the column; the repaired rows stay. @return void */
    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn('money_settled_at'));
    }
};
