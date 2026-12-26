<?php

/**
 * @file 2026_12_29_000003_shop_category_old_addresses.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_29_000003_shop_category_old_addresses.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Addresses categories had before - links to them lead to the present one.
 * @dependencies shop_categories
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Creates the table. @return void */
    public function up(): void
    {
        if (Schema::hasTable('shop_category_old_slugs')) {
            return;
        }
        Schema::create('shop_category_old_slugs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('category_id');
            $table->string('slug', 200)->unique();
            $table->timestamp('created_at')->nullable();
            $table->foreign('category_id')->references('id')->on('shop_categories')->cascadeOnDelete();
        });
    }

    /** @description Drops the table. @return void */
    public function down(): void
    {
        Schema::dropIfExists('shop_category_old_slugs');
    }
};
