<?php

/**
 * @file 2026_12_30_000002_shop_warehouses.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_30_000002_shop_warehouses.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Warehouses and stores of the e-shop. The main one always exists; `warehouse_id` NULL everywhere means the main one, so the stock, the orders and the
 *   documents of an e-shop with one warehouse need no change. Pieces of the main one are not stored: they are the rest of the total.
 * @dependencies Authorship
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> Documents that belong to a warehouse. */
    private const DOCUMENTS = ['shop_stock_movements', 'shop_purchase_orders', 'shop_stocktakes', 'shop_shipments'];

    /**
     * @description Creates the tables and the main warehouse; an e-shop whose kind was already chosen does not get more warehouses by itself.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_warehouses', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100);
            $table->string('type', 20)->default('warehouse')->comment('warehouse | store');
            $table->boolean('is_main')->default(false);
            $table->string('address', 255)->nullable();
            $table->string('opening_hours', 500)->nullable()->comment('Shown to the customers of a store');
            $table->string('phone', 30)->nullable();
            $table->boolean('pickup')->default(false)->comment('Customers pick orders up here');
            $table->integer('sort_order')->default(0)->comment('Orders are taken from the first one that has the goods');
            $table->string('notes', 1000)->nullable()->comment('Internal');
            Authorship::columns($table);
            $table->timestamps();
            $table->softDeletes();
        });
        DB::table('shop_warehouses')->insert(['name' => 'Hlavní sklad', 'type' => 'warehouse', 'is_main' => true, 'created_at' => now(), 'updated_at' => now()]);

        Schema::create('shop_warehouse_stock', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('warehouse_id')->comment('Never the main one');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('variant_id')->default(0)->comment('0 = the product itself');
            $table->integer('pieces')->default(0)->comment('Pieces for sale');
            $table->unique(['warehouse_id', 'product_id', 'variant_id'], 'shop_warehouse_stock_goods');
            $table->index(['product_id', 'variant_id'], 'shop_warehouse_stock_product');
            $table->foreign('warehouse_id')->references('id')->on('shop_warehouses')->restrictOnDelete();
            $table->foreign('product_id')->references('id')->on('shop_products')->cascadeOnDelete();
        });
        Schema::create('shop_order_item_sources', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_item_id');
            $table->unsignedInteger('warehouse_id')->comment('Never the main one');
            $table->integer('pieces')->comment('Pieces of the line set aside there, without the ones in a parcel');
            $table->unique(['order_item_id', 'warehouse_id'], 'shop_order_item_sources_place');
            $table->foreign('order_item_id')->references('id')->on('shop_order_items')->cascadeOnDelete();
            $table->foreign('warehouse_id')->references('id')->on('shop_warehouses')->restrictOnDelete();
        });
        foreach (self::DOCUMENTS as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->unsignedInteger('warehouse_id')->nullable()->comment('NULL = the main warehouse');
                $table->foreign('warehouse_id', "{$name}_warehouse")->references('id')->on('shop_warehouses')->restrictOnDelete();
            });
        }
        foreach (DB::table('shop_site_settings')->whereNotNull('switched_off')->get(['id', 'switched_off']) as $row) {
            $off = array_values(array_unique([...(json_decode((string) $row->switched_off, true) ?: []), 'warehouses']));
            DB::table('shop_site_settings')->where('id', $row->id)->update(['switched_off' => json_encode($off)]);
        }
    }

    /**
     * @description Removes the warehouses; the total number of pieces stays.
     * @return void
     */
    public function down(): void
    {
        foreach (self::DOCUMENTS as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropForeign("{$name}_warehouse");
                $table->dropColumn('warehouse_id');
            });
        }
        Schema::dropIfExists('shop_order_item_sources');
        Schema::dropIfExists('shop_warehouse_stock');
        Schema::dropIfExists('shop_warehouses');
        foreach (DB::table('shop_site_settings')->whereNotNull('switched_off')->get(['id', 'switched_off']) as $row) {
            $off = array_values(array_diff(json_decode((string) $row->switched_off, true) ?: [], ['warehouses']));
            DB::table('shop_site_settings')->where('id', $row->id)->update(['switched_off' => json_encode($off)]);
        }
    }
};
