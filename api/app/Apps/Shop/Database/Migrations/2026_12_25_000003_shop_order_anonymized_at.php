<?php
/**
 * @file 2026_12_25_000003_shop_order_anonymized_at.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_25_000003_shop_order_anonymized_at.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description When the personal data of an order were erased by the retention (ShopOrder::anonymize()).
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
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dateTime('anonymized_at')->nullable()->comment('Personal data erased'));
    }

    /**
     * @description Removes the column.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn('anonymized_at'));
    }
};
