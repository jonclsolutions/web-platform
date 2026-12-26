<?php

/**
 * @file 2027_01_01_000004_shop_reviews_of_buyers.php
 * @path app/Apps/Shop/Database/Migrations/2027_01_01_000004_shop_reviews_of_buyers.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reviews of the goods: the table prepared long ago gets the order the review belongs to - only a buyer can write one. A new part of the e-shop, off at first.
 * @dependencies shop_reviews, shop_orders, shop_site_settings
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private const PARTS = ['reviews'];

    /**
     * @description Adds the columns; an e-shop that already chose its parts gets the new one switched off.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_reviews', function (Blueprint $table) {
            $table->unsignedInteger('order_id')->nullable()->after('product_id')->comment('Order that proves the purchase');
            $table->string('author', 60)->nullable()->comment('Name the buyer wants to be shown');
            $table->foreign('order_id')->references('id')->on('shop_orders')->cascadeOnDelete();
            $table->unique(['order_id', 'product_id']);
        });
        $this->rewrite(fn (array $off) => array_values(array_unique([...$off, ...self::PARTS])));
    }

    /**
     * @description Removes them.
     * @return void
     */
    public function down(): void
    {
        $this->rewrite(fn (array $off) => array_values(array_diff($off, self::PARTS)));
        Schema::table('shop_reviews', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
            $table->dropUnique(['order_id', 'product_id']);
            $table->dropColumn(['order_id', 'author']);
        });
    }

    /** @description Rewrites the stored choice. */
    private function rewrite(callable $change): void
    {
        foreach (DB::table('shop_site_settings')->whereNotNull('switched_off')->get(['id', 'switched_off']) as $row) {
            DB::table('shop_site_settings')->where('id', $row->id)->update(['switched_off' => json_encode($change((array) json_decode($row->switched_off, true)))]);
        }
    }
};
