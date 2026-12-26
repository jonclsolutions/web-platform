<?php

/**
 * @file app/Apps/Shop/Database/Migrations/2026_12_25_000010_shop_billing_address.php
 * @path Address of the buyer on the document when it is not the delivery address (shop_orders.billing_*). The Czech texts of the e-mails get its label.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description shop_orders, ShopOrderEmailTemplate
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns and completes the Czech texts of the e-mails.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->string('billing_address')->nullable()->comment('NULL = the same as the delivery address');
            $table->string('billing_city', 100)->nullable();
            $table->string('billing_postal_code', 10)->nullable();
            $table->string('billing_country', 2)->nullable();
        });
        $settings = ShopSiteSetting::query()->first();
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
    }

    /**
     * @description Drops the columns; the completed texts of the e-mails stay (harmless).
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn(['billing_address', 'billing_city', 'billing_postal_code', 'billing_country']));
    }
};
