<?php
/**
 * @file 2026_12_25_000004_shop_category_addresses.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_25_000004_shop_category_addresses.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The address of a category is unique in the whole e-shop (until now only on its level), so the catalogue can be opened by it.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Numbers the repeated addresses (the oldest category keeps its own) and makes them unique.
     * @return void
     */
    public function up(): void
    {
        $taken = [];
        foreach (DB::table('shop_categories')->orderBy('id')->get(['id', 'slug']) as $category) {
            $base = $category->slug !== '' ? $category->slug : "category-{$category->id}";
            for ($slug = $base, $n = 2; isset($taken[mb_strtolower($slug)]) || ($slug !== $category->slug && DB::table('shop_categories')->where('slug', $slug)->exists()); $n++) {
                $slug = mb_substr($base, 0, 140) . "-{$n}";
            }
            $taken[mb_strtolower($slug)] = true;
            if ($slug !== $category->slug) {
                DB::table('shop_categories')->where('id', $category->id)->update(['slug' => $slug]);
            }
        }
        Schema::table('shop_categories', fn (Blueprint $table) => $table->unique('slug', 'uq_shop_categories_slug'));
    }

    /**
     * @description Removes the rule, the numbered addresses stay.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_categories', fn (Blueprint $table) => $table->dropUnique('uq_shop_categories_slug'));
    }
};
