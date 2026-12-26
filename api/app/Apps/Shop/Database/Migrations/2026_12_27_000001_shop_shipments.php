<?php

/**
 * @file 2026_12_27_000001_shop_shipments.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_27_000001_shop_shipments.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Parcels of an order that is sent in more parts and the goods in each. The Czech texts of the e-mails get the ones about a part of an order.
 * @dependencies Authorship, shop_orders, shop_order_items, ShopOrderEmailTemplate
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the tables and completes the Czech texts of the e-mails.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_shipments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_id');
            $table->string('tracking_number', 100)->nullable();
            Authorship::columns($table);
            $table->timestamps();
            $table->foreign('order_id')->references('id')->on('shop_orders')->cascadeOnDelete();
        });
        Schema::create('shop_shipment_items', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('shipment_id');
            $table->unsignedInteger('order_item_id');
            $table->unsignedInteger('quantity');
            $table->unique(['shipment_id', 'order_item_id']);
            $table->foreign('shipment_id')->references('id')->on('shop_shipments')->cascadeOnDelete();
            $table->foreign('order_item_id')->references('id')->on('shop_order_items')->cascadeOnDelete();
        });
        $settings = ShopSiteSetting::query()->first();
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
    }

    /**
     * @description Drops the tables; the completed texts of the e-mails stay (harmless).
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_shipment_items');
        Schema::dropIfExists('shop_shipments');
    }
};
