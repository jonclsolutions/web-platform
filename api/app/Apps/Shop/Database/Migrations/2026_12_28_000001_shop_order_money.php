<?php

/**
 * @file 2026_12_28_000001_shop_order_money.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_28_000001_shop_order_money.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Money of an order as it really is: what was paid, what was returned and the difference that waits after a
 *   change of a paid order. Existing orders get the values from their state and their online refunds. An order in the trash does not
 *   use its coupon any more, so the uses of the ones that are there now are given back.
 * @dependencies shop_orders, shop_payments, shop_coupons
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns and fills them in.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasColumn('shop_orders', 'paid_amount')) {
            return;
        }
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->decimal('paid_amount', 10, 2)->nullable()->after('final_amount');
            $table->decimal('refunded_amount', 10, 2)->default(0)->after('paid_amount');
            $table->decimal('amount_due', 10, 2)->default(0)->after('refunded_amount');
        });
        DB::table('shop_orders')->whereIn('payment_status', ['paid', 'refunded'])->update(['paid_amount' => DB::raw('final_amount')]);
        DB::table('shop_orders')->where('payment_status', 'refunded')->update(['refunded_amount' => DB::raw('final_amount')]);
        // Parts returned online; a payment that never settled the order does not count.
        $parts = DB::table('shop_payments')->where('refunded_amount', '>', 0)
            ->where(fn ($query) => $query->whereNull('problem')->orWhereIn('problem', ['dispute', 'lost']))
            ->groupBy('order_id')->selectRaw('order_id, SUM(refunded_amount) AS amount')->pluck('amount', 'order_id');
        foreach ($parts as $id => $amount) {
            DB::table('shop_orders')->where('id', $id)->where('payment_status', 'paid')->update(['refunded_amount' => $amount]);
        }
        $this->moveTrashedUses(-1);
    }

    /**
     * @description Drops the columns; the orders in the trash use their coupons again.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['paid_amount', 'refunded_amount', 'amount_due']));
        $this->moveTrashedUses(1);
    }

    /**
     * @description Adds or takes the uses of the coupons by the orders in the trash (a canceled one has none).
     * @param int $sign 1 = add, -1 = take.
     * @return void
     */
    private function moveTrashedUses(int $sign): void
    {
        $uses = DB::table('shop_orders')->whereNotNull('deleted_at')->whereNotNull('coupon_id')->where('status', '!=', 'canceled')
            ->groupBy('coupon_id')->selectRaw('coupon_id, COUNT(*) AS uses')->pluck('uses', 'coupon_id');
        foreach ($uses as $id => $count) {
            $now = (int) DB::table('shop_coupons')->where('id', $id)->value('usage_count');
            DB::table('shop_coupons')->where('id', $id)->update(['usage_count' => max(0, $now + $sign * (int) $count)]);
        }
    }
};
