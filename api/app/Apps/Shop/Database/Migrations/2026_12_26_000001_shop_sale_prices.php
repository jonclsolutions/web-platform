<?php

/**
 * @file app/Apps/Shop/Database/Migrations/2026_12_26_000001_shop_sale_prices.php
 * @path Sale prices of the goods with the time they apply, and the record of the prices the goods were offered for (shop_price_log) - the law wants the lowest price of the 30 days before a discount next to it.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description shop_product_prices, shop_products
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns and starts the record with the prices of now, valid since their last change.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_product_prices', function (Blueprint $table) {
            $table->decimal('sale_price_eur', 10, 2)->nullable()->comment('With VAT, NULL = no sale');
            $table->text('sale_currency_prices')->nullable()->comment('JSON: currency => sale price with VAT');
            $table->dateTime('sale_from')->nullable()->comment('UTC, NULL = at once');
            $table->dateTime('sale_to')->nullable()->comment('UTC, the first moment without the sale; NULL = until it is ended');
            $table->text('sale_reference')->nullable()->comment('JSON: currency => lowest price of the 30 days before the discount (SalePrices)');
        });
        Schema::create('shop_price_log', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('variant_id')->nullable()->comment('NULL = price of the product');
            $table->boolean('offered')->default(true)->comment('The goods were switched on');
            $table->text('prices')->comment('JSON: currency => price with VAT');
            $table->text('sale_prices')->nullable()->comment('JSON: currency => sale price with VAT');
            $table->dateTime('sale_from')->nullable();
            $table->dateTime('sale_to')->nullable();
            $table->dateTime('valid_from');
            $table->index(['product_id', 'variant_id', 'valid_from']);
            $table->foreign('product_id')->references('id')->on('shop_products')->cascadeOnDelete();
            $table->foreign('variant_id')->references('id')->on('shop_product_variants')->cascadeOnDelete();
        });
        DB::table('shop_product_prices')->join('shop_products', 'shop_products.id', '=', 'shop_product_prices.product_id')->orderBy('shop_product_prices.id')
            ->select(['shop_product_prices.*', 'shop_products.is_active', 'shop_products.deleted_at as product_deleted_at'])
            ->chunk(500, function ($rows): void {
                DB::table('shop_price_log')->insert($rows->filter(fn ($row) => $row->price_eur_with_vat !== null)->map(fn ($row) => [
                    'product_id' => $row->product_id, 'variant_id' => $row->variant_id, 'offered' => (bool) $row->is_active && $row->product_deleted_at === null,
                    'prices' => json_encode(['EUR' => (float) $row->price_eur_with_vat] + (json_decode((string) ($row->currency_prices ?? ''), true) ?: [])),
                    'valid_from' => $row->updated_at ?? $row->created_at ?? now(),
                ])->values()->all());
            });
    }

    /**
     * @description Drops the record and the sale prices.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_price_log');
        Schema::table('shop_product_prices', fn (Blueprint $table) => $table->dropColumn(['sale_price_eur', 'sale_currency_prices', 'sale_from', 'sale_to', 'sale_reference']));
    }
};
