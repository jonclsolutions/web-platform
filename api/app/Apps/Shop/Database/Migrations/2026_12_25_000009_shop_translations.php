<?php

/**
 * @file 2026_12_25_000009_shop_translations.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_25_000009_shop_translations.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Names and descriptions of the goods, variants, categories, shipping and payment methods in the other languages of the e-shop
 *   (`translations`: field => language => text), and the names of the goods a buyer ordered in another language.
 * @note The columns *_en of the products (never shown anywhere) move there and go. A text column, not json: the search ignores the case then.
 * @dependencies ShopProduct, HasTranslations
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> Tables with texts per language. */
    private const TABLES = ['shop_products', 'shop_product_variants', 'shop_categories', 'shop_shipping_methods', 'shop_payment_methods'];

    /** @var array<int, string> Fields of the old English columns. */
    private const FIELDS = ['name', 'short_description', 'description'];

    /**
     * @description Adds the columns, moves the English texts and drops their columns.
     * @return void
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->mediumText('translations')->nullable()->comment('JSON: field => language => text'));
        }
        Schema::table('shop_order_items', function (Blueprint $t) {
            $t->string('buyer_product_name')->nullable()->comment('Name in the language of the order, NULL = product_name');
            $t->string('buyer_variant_name')->nullable()->comment('NULL = variant_name');
        });
        foreach (DB::table('shop_products')->orderBy('id')->get(['id', 'name_en', 'short_description_en', 'description_en']) as $row) {
            $texts = [];
            foreach (self::FIELDS as $field) {
                if (trim((string) $row->{"{$field}_en"}) !== '') {
                    $texts[$field] = ['en' => $row->{"{$field}_en"}];
                }
            }
            if ($texts) {
                DB::table('shop_products')->where('id', $row->id)->update(['translations' => json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
        }
        Schema::table('shop_products', fn (Blueprint $t) => $t->dropColumn(['name_en', 'short_description_en', 'description_en']));
    }

    /**
     * @description English columns back with their texts, the others are lost.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_products', function (Blueprint $t) {
            $t->string('name_en', 200)->nullable();
            $t->string('short_description_en', 500)->nullable();
            $t->text('description_en')->nullable();
        });
        foreach (DB::table('shop_products')->whereNotNull('translations')->get(['id', 'translations']) as $row) {
            $texts = json_decode($row->translations, true) ?: [];
            DB::table('shop_products')->where('id', $row->id)->update(['name_en' => $texts['name']['en'] ?? null, 'short_description_en' => $texts['short_description']['en'] ?? null, 'description_en' => $texts['description']['en'] ?? null]);
        }
        Schema::table('shop_order_items', fn (Blueprint $t) => $t->dropColumn(['buyer_product_name', 'buyer_variant_name']));
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('translations'));
        }
    }
};
