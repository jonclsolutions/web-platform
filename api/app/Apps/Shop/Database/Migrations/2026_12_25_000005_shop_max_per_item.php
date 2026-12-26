<?php
/**
 * @file 2026_12_25_000005_shop_max_per_item.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_25_000005_shop_max_per_item.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description How many pieces of one item a customer may put into an order (null = as many as are in stock).
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the column.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->unsignedSmallInteger('max_per_item')->nullable()->comment('Pieces of one item in an order of the e-shop, null = no limit'));
    }

    /**
     * @description Removes the column.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn('max_per_item'));
    }
};
