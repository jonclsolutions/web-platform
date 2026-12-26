<?php
/**
 * @file 2026_12_25_000006_shop_weights_and_coupon_per_customer.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_25_000006_shop_weights_and_coupon_per_customer.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Weight of goods (the limit of a shipping method had nothing to compare with) and how many times one customer may use a coupon.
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
        Schema::table('shop_products', fn (Blueprint $table) => $table->decimal('weight', 8, 3)->nullable()->comment('Weight of one piece with its packaging in kg'));
        Schema::table('shop_product_variants', fn (Blueprint $table) => $table->decimal('weight', 8, 3)->nullable()->comment('Weight in kg, NULL = the one of the product'));
        Schema::table('shop_coupons', fn (Blueprint $table) => $table->unsignedInteger('max_usage_per_customer')->nullable()->comment('Uses by one e-mail, NULL = no limit'));
    }

    /**
     * @description Removes the columns.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_products', fn (Blueprint $table) => $table->dropColumn('weight'));
        Schema::table('shop_product_variants', fn (Blueprint $table) => $table->dropColumn('weight'));
        Schema::table('shop_coupons', fn (Blueprint $table) => $table->dropColumn('max_usage_per_customer'));
    }
};
