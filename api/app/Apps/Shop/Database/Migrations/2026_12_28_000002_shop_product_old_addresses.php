<?php

/**
 * @file 2026_12_28_000002_shop_product_old_addresses.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_28_000002_shop_product_old_addresses.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Addresses the products had before, so that links in search engines, e-mails and messages go on working.
 * @dependencies shop_products
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasTable('shop_product_old_slugs')) {
            return;
        }
        Schema::create('shop_product_old_slugs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('product_id');
            $table->string('slug', 200)->unique();
            $table->timestamp('created_at')->nullable();
            $table->foreign('product_id')->references('id')->on('shop_products')->cascadeOnDelete();
        });
    }

    /**
     * @description Drops the table.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_product_old_slugs');
    }
};
