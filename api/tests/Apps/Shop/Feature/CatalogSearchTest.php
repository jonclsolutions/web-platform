<?php

/**
 * @file CatalogSearchTest.php
 * @path api/tests/Apps/Shop/Feature/CatalogSearchTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of finding goods in the e-shop: the order of the results, words that say nothing, old addresses of categories and
 *   sold out goods in the price of a cart.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Support\WordSearch;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description GET /api/shop/public/products and POST /api/shop/checkout/quote.
 */
class CatalogSearchTest extends TestCase
{
    use ShopFixtures;

    /** @description Names of the found goods in their order. */
    private function found(array $query): array
    {
        return $this->getJson('/api/shop/public/products?' . http_build_query($query))->assertOk()->json('data.*.name');
    }

    /**
     * @description The goods named by the word come first, then the ones with such a variant, those that only mention it last; the newest first
     *   among the equal; a chosen sorting stays.
     * @input  Two T-shirts, a parcel with a T-shirt variant and a powder that washes T-shirts, the powder is the newest.
     * @output T-shirts, the parcel, the powder; by the name; newest first; also by a word in another form and by the code.
     */
    public function test_the_best_matches_come_first(): void
    {
        $old = $this->product(['name' => 'Tričko modré', 'is_active' => true, 'sku' => 'TR-1']);
        $set = $this->product(['name' => 'Balíček', 'is_active' => true]);
        $this->variant($set, ['variant_name' => 'Tričko a hrnek']);
        $new = $this->product(['name' => 'Tričko bílé', 'is_active' => true]);
        $powder = $this->product(['name' => 'Prášek', 'is_active' => true, 'description' => 'Vypere každé tričko.']);
        foreach ([[$old, 9], [$set, 5], [$new, 3], [$powder, 1]] as [$product, $days]) {
            $product->forceFill(['created_at' => now()->subDays($days)])->saveQuietly();
        }

        $this->assertSame(['Tričko bílé', 'Tričko modré', 'Balíček', 'Prášek'], $this->found(['search' => 'tričko', 'sort_by' => 'match']));
        $this->assertSame(['Tričko bílé', 'Tričko modré', 'Balíček', 'Prášek'], $this->found(['search' => 'trička', 'sort_by' => 'match']));
        $this->assertSame(['Balíček', 'Prášek', 'Tričko bílé', 'Tričko modré'], $this->found(['search' => 'tričko', 'sort_by' => 'name', 'sort_direction' => 'asc']));
        $this->assertSame('Prášek', $this->found(['search' => 'tričko'])[0]);
        $this->assertSame(['Tričko modré'], $this->found(['search' => 'TR-1', 'sort_by' => 'match']));
        $this->assertCount(4, $this->found(['sort_by' => 'match']));
    }

    /**
     * @description Joining words do not hide the goods; alone they are looked for, a size in a capital letter as well.
     */
    public function test_joining_words_are_left_out(): void
    {
        $this->product(['name' => 'Triko děti', 'is_active' => true]);
        $this->assertSame(['Triko děti'], $this->found(['search' => 'triko pro děti']));
        $this->assertSame(['Triko děti'], $this->found(['search' => 'Triko Pro děti']));
        $this->assertSame([['mug', 'mum'], ['pro'], ['triko', 'S'], ['triko']], array_map(WordSearch::words(...), ['mug for the mum', 'pro', 'triko S', 'triko s']));
    }

    /**
     * @description A category keeps its old addresses until another one takes them; the answer tells the present address, null for a category that
     *   is gone or switched off.
     * @input  Address mugs changed to cups; the goods by both and by the id; a new category mugs; an unknown one; the category switched off.
     * @output The goods and meta.category cups; the new category's; nothing and null; null; no meta without a category.
     */
    public function test_an_old_address_of_a_category_works(): void
    {
        $category = $this->category(['name' => 'Mugs', 'slug' => 'mugs']);
        $this->product(['name' => 'Mug', 'category_id' => $category->id, 'is_active' => true])->categories()->sync([$category->id]);
        $category->update(['slug' => 'cups']);
        $meta = fn (string $address) => $this->getJson("/api/shop/public/products?category={$address}")->assertOk();
        foreach (['cups', 'mugs', (string) $category->id] as $address) {
            $this->assertSame([1, 'cups'], [$meta($address)->json('meta.total'), $meta($address)->json('meta.category')], $address);
        }
        $this->assertSame([0, null], [$meta('gone')->json('meta.total'), $meta('gone')->json('meta.category')]);
        $this->assertArrayNotHasKey('category', $this->getJson('/api/shop/public/products')->json('meta'));

        $category->update(['is_active' => false]);
        $this->assertNull($meta('cups')->json('meta.category'));
        $other = $this->category(['name' => 'New mugs', 'slug' => 'mugs']);
        $this->assertSame($other->id, ShopCategory::bySlugOrId('mugs')->id);
    }

    /**
     * @description Sold out goods are in no sum of the cart; goods of which only fewer pieces are left are.
     * @input  One piece for 100 in stock, sold out goods for 100, three pieces of two left.
     * @output goods 100; 400; the lines keep their price and problem.
     */
    public function test_sold_out_goods_cost_nothing(): void
    {
        $price = ['price_eur_with_vat' => 100];
        [$sold, $gone, $few] = [$this->product(['is_active' => true, 'stock_quantity' => 1], $price), $this->product(['is_active' => true, 'stock_quantity' => 0], $price), $this->product(['is_active' => true, 'stock_quantity' => 2], $price)];
        $quote = fn (array $pieces) => $this->postJson('/api/shop/checkout/quote', ['items' => array_map(fn ($row) => ['product_id' => $row[0]->id, 'quantity' => $row[1]], $pieces)])->assertOk();
        $this->assertSame([100, 0], [(int) $quote([[$sold, 1], [$gone, 1]])->json('data.totals.total_amount'), (int) $quote([[$sold, 1], [$gone, 1]])->json('data.lines.1.total')]);
        $this->assertSame([100, 'out_of_stock'], [(int) $quote([[$gone, 1]])->json('data.lines.0.unit_price'), $quote([[$gone, 1]])->json('data.lines.0.problem')]);
        $this->assertSame(400, (int) $quote([[$sold, 1], [$few, 3]])->json('data.totals.total_amount'));
    }
}
