<?php

/**
 * @file 2026_12_25_000007_shop_purchase_orders.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_25_000007_shop_purchase_orders.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Orders of goods at the suppliers, and what a supplier says about the goods: its code, the smallest quantity, the delivery time.
 * @note The names of the supplier and of the goods are copied - the order stays readable when they are deleted.
 * @dependencies Authorship, shop_suppliers, shop_products
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the tables and adds the columns.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_purchase_orders', function (Blueprint $table) {
            $table->increments('id');
            $table->string('number', 30)->unique();
            $table->unsignedInteger('supplier_id')->nullable()->index();
            $table->string('supplier_name');
            $table->string('status', 20)->default('draft')->index()->comment('draft / ordered / partial / received / canceled');
            $table->string('note', 500)->nullable();
            $table->date('expected_on')->nullable();
            $table->dateTime('ordered_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            Authorship::columns($table);
            $table->timestamps();
        });
        Schema::create('shop_purchase_order_items', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('purchase_order_id');
            $table->unsignedInteger('product_id')->index();
            $table->unsignedInteger('variant_id')->nullable();
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('sku', 100)->nullable();
            $table->string('supplier_code', 100)->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('received')->default(0)->comment('Pieces that came');
            $table->decimal('unit_cost', 12, 4)->nullable()->comment('Purchase price of a piece in EUR without VAT');
            $table->foreign('purchase_order_id')->references('id')->on('shop_purchase_orders')->cascadeOnDelete();
        });
        Schema::table('shop_products', function (Blueprint $table) {
            $table->string('supplier_code', 100)->nullable()->comment('Code of the goods at the supplier');
            $table->unsignedInteger('supplier_min_quantity')->nullable()->comment('Smallest quantity the supplier sells');
            $table->unsignedSmallInteger('supplier_delivery_days')->nullable()->comment('Delivery time of the supplier in days');
        });
        Schema::table('shop_product_variants', fn (Blueprint $table) => $table->string('supplier_code', 100)->nullable()->comment('Code at the supplier, NULL = the one of the product'));
    }

    /**
     * @description Drops the tables and the columns.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_product_variants', fn (Blueprint $table) => $table->dropColumn('supplier_code'));
        Schema::table('shop_products', fn (Blueprint $table) => $table->dropColumn(['supplier_code', 'supplier_min_quantity', 'supplier_delivery_days']));
        Schema::dropIfExists('shop_purchase_order_items');
        Schema::dropIfExists('shop_purchase_orders');
    }
};
