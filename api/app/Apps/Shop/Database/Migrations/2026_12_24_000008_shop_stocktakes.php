<?php

/**
 * @file 2026_12_24_000008_shop_stocktakes.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000008_shop_stocktakes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Stock-taking: a list of goods to count and what was found.
 * @note `expected` is stored at the moment an item is counted, not at the start: goods are sold and sent while the
 *   counting goes on. The difference is therefore right also when the stock-taking is closed days later.
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the stock-takings and their items.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_stocktakes', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100);
            $table->string('status', 20)->default('open')->index()->comment('open / closed / canceled');
            $table->string('note', 500)->nullable();
            $table->dateTime('closed_at')->nullable();
            Authorship::columns($table);
            $table->timestamps();
        });
        Schema::create('shop_stocktake_items', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('stocktake_id');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('variant_id')->nullable();
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('sku', 100)->nullable();
            $table->integer('expected')->nullable()->comment('Pieces in the warehouse by the system when it was counted');
            $table->unsignedInteger('counted')->nullable()->comment('Found pieces, NULL = not counted yet');
            $table->dateTime('counted_at')->nullable();
            $table->foreign('stocktake_id')->references('id')->on('shop_stocktakes')->cascadeOnDelete();
        });
    }

    /**
     * @description Drops both tables.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_stocktake_items');
        Schema::dropIfExists('shop_stocktakes');
    }
};
