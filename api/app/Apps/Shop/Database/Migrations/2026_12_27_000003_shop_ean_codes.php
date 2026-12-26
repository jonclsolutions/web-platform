<?php

/**
 * @file 2026_12_27_000003_shop_ean_codes.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_27_000003_shop_ean_codes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Codes of the packages (EAN / GTIN) of the products and variants, also at the goods of a stock-taking.
 * @dependencies shop_products, shop_product_variants, shop_stocktake_items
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
        foreach (['shop_products', 'shop_product_variants'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('ean', 14)->nullable()->index()->comment('EAN / GTIN, 8, 12, 13 or 14 digits'));
        }
        Schema::table('shop_stocktake_items', fn (Blueprint $t) => $t->string('ean', 14)->nullable());
    }

    /**
     * @description Drops the columns.
     * @return void
     */
    public function down(): void
    {
        foreach (['shop_products', 'shop_product_variants'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex(["ean"]));
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('ean'));
        }
        Schema::table('shop_stocktake_items', fn (Blueprint $t) => $t->dropColumn('ean'));
    }
};
