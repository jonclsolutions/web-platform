<?php

/**
 * @file StorefrontTest.php
 * @path api/tests/Apps/Shop/Feature/StorefrontTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the public storefront (ShopProductController public methods,
 *   ShopPublicController): product list / detail without internal data, stock check, shipping
 *   and payment methods without gateway config, coupon check with its rate limit.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures; Storage fake (public disk).
 */

namespace Tests\Apps\Shop\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/public/*.
 */
class StorefrontTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description Public list: only active products, search, category, price range, page size
     *   capped at 100; never the purchase price.
     * @input A (Lamp, cat X, 121), B (Chair, 242), C inactive; per_page 1000; per_page 1.
     * @output [B, A]; filters; per_page 100; no cost_price_eur anywhere.
     */
    public function test_product_list(): void
    {
        $x = $this->category(['name' => 'X']);
        $a = $this->product(['name' => 'Lamp', 'category_id' => $x->id]);
        $a->forceFill(['created_at' => now()->subDay()])->save();
        $b = $this->product(['name' => 'Chair'], ['price_eur_with_vat' => 242]);
        $this->product(['name' => 'Hidden'])->update(['is_active' => false]);

        $ids = fn (string $q) => array_column($this->getJson("/api/shop/public/products?{$q}")->json('data'), 'id');
        $this->assertSame([$b->id, $a->id], $ids(''));
        $this->assertSame([$a->id], $ids('search=lamp'));
        $this->assertSame([$a->id], $ids("category={$x->id}"));
        $this->assertSame([$b->id], $ids('price_from=200'));
        $this->assertSame([$a->id], $ids('price_to=200'));
        $this->assertSame([$a->id, $b->id], $ids('sort_by=name&sort_direction=desc'));

        $response = $this->getJson('/api/shop/public/products?per_page=1000')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->assertArrayNotHasKey('cost_price_eur', $response->json('data.0.prices'));
        $this->assertSame(121.0, (float) $response->json('data.1.prices.price_with_vat'));
        $this->getJson('/api/shop/public/products?per_page=1')->assertJson(['meta' => ['per_page' => 1, 'last_page' => 2]]);
    }

    /**
     * @description Public detail by id or slug with images (sorted) and variants, without
     *   purchase prices; inactive / unknown products answer 404.
     * @input Product 'desk-lamp' with images (sort 2, 1) and a priced variant; inactive product.
     * @output Same product by id and slug; images ordered; no cost price in product / variant, exactly the public fields; 404s.
     */
    public function test_product_detail(): void
    {
        Storage::fake('public');
        $product = $this->product(['name' => 'Desk Lamp']);
        $this->image($product, 'b.jpg', ['sort_order' => 2]);
        $this->image($product, 'a.jpg', ['sort_order' => 1, 'is_primary' => true]);
        $this->variant($product, ['variant_name' => 'Black'], ['price_eur_with_vat' => 99, 'cost_price_eur' => 10]);
        $inactive = $this->product(['name' => 'Off']);
        $inactive->update(['is_active' => false]);

        $json = $this->getJson("/api/shop/public/products/{$product->id}")->assertOk()
            ->assertJsonPath('data.variants.0.prices.price_with_vat', 99)->json('data');
        $this->assertArrayNotHasKey('cost_price_eur', $json['prices']);
        $this->assertArrayNotHasKey('cost_price_eur', $json['variants'][0]['prices']);
        $this->assertStringEndsWith('/storage/products/a.jpg', $json['images'][0]['url']);
        // Only what the storefront shows: no supplier, dates, settings and marks of the record.
        $this->assertSame(['id', 'slug', 'sku', 'ean', 'name', 'short_description', 'description', 'category', 'categories', 'prices', 'unit_code', 'unit_quantity', 'manufacturer', 'model_type', 'safety_info', 'stock_quantity', 'is_featured', 'images', 'variants'], array_keys($json));
        $this->assertSame(['id', 'variant_id', 'url', 'alt_text', 'is_primary'], array_keys($json['images'][0]));
        foreach (['supplier', 'created_at', 'updated_at', 'deleted_at', 'warning', 'weight', 'product_id'] as $internal) {
            $this->assertStringNotContainsString("\"{$internal}", json_encode($json));
        }
        $this->getJson('/api/shop/public/products/desk-lamp')->assertOk()->assertJsonPath('data.id', $product->id);
        $this->getJson("/api/shop/public/products/{$inactive->id}")->assertStatus(404)->assertJson(['message' => 'Product not found or not active.']);
        $this->getJson('/api/shop/public/products/nope')->assertStatus(404);
    }

    /**
     * @description Only goods that can be sold are shown: with a price and in a category that is switched on with everything above it.
     *   A category shows the goods of everything under it.
     * @input Clothes > T-shirts > Kids with goods in Kids; no price; T-shirts switched off; the category of a product without a parent.
     * @output Found under Clothes and Kids; not the one without a price; after switching off nothing in the list, the detail 404, the stock
     *   check false, not in the sitemap.
     */
    public function test_goods_of_categories(): void
    {
        $clothes = $this->category(['name' => 'Clothes']);
        $shirts = $this->category(['name' => 'T-shirts', 'parent_id' => $clothes->id]);
        $kids = $this->category(['name' => 'Kids', 'parent_id' => $shirts->id]);
        $shirt = $this->product(['name' => 'Shirt', 'category_id' => $kids->id]);
        $this->product(['name' => 'Free', 'category_id' => $kids->id], null);
        $other = $this->product(['name' => 'Other']);

        $ids = fn (string $q = '') => array_column($this->getJson("/api/shop/public/products?{$q}")->assertOk()->json('data'), 'id');
        $this->assertSame([$shirt->id], $ids("category={$clothes->slug}"));
        $this->assertSame([$shirt->id], $ids("category={$kids->slug}"));
        $this->assertEqualsCanonicalizing([$shirt->id, $other->id], $ids());

        $shirts->update(['is_active' => false]);
        $this->assertSame([$other->id], $ids());
        $this->assertSame([], $ids("category={$clothes->slug}"));
        $this->getJson('/api/shop/public/products/shirt')->assertNotFound();
        $this->getJson("/api/shop/public/products/{$shirt->id}/check-stock?quantity=1")->assertJsonPath('data.available', false);
        $this->assertNotContains('/shop/products/shirt', (new \App\Apps\Shop\ShopApp())->sitemapPaths());
        // A circle in the data does not hang the shop.
        \Illuminate\Support\Facades\DB::table('shop_categories')->where('id', $clothes->id)->update(['parent_id' => $kids->id]);
        $this->assertSame([$other->id], $ids());
    }

    /**
     * @description The price of the catalogue is the lowest one of the variants in stock; sorting and the filter use the same price, also in
     *   another currency. Codes of the goods and of the variants can be searched. An address of digits is an address first.
     * @input A 300; B 10; C 50 with variants 40 (sold out), 45 and one without a price; D "1984" 200; CZK prices of A and C.
     * @output list_price and price_from; both orders; the range 44-46; CZK; codes; the slug 1984.
     */
    public function test_list_price_sorting_and_codes(): void
    {
        $a = $this->product(['name' => 'A', 'sku' => 'KOD-A1'], ['price_eur_with_vat' => 300, 'currency_prices' => ['CZK' => 900]]);
        $b = $this->product(['name' => 'B'], ['price_eur_with_vat' => 10]);
        $c = $this->product(['name' => 'C'], ['price_eur_with_vat' => 50, 'currency_prices' => ['CZK' => 1200]]);
        $this->variant($c, ['variant_name' => 'Red', 'stock_quantity' => 0], ['price_eur_with_vat' => 40]);
        $this->variant($c, ['variant_name' => 'Blue', 'sku_variant' => 'VAR-77'], ['price_eur_with_vat' => 45, 'currency_prices' => ['CZK' => 1100]]);
        $this->variant($c, ['variant_name' => 'Green']);
        $d = $this->product(['name' => 'Nineteen', 'slug' => '1984'], ['price_eur_with_vat' => 200]);
        $get = fn (string $q) => $this->getJson("/api/shop/public/products?{$q}")->assertOk()->json('data');
        $ids = fn (string $q) => array_column($get($q), 'id');

        $this->assertSame([$b->id, $c->id, $d->id, $a->id], $ids('sort_by=price&sort_direction=asc'));
        $this->assertSame([$a->id, $d->id, $c->id, $b->id], $ids('sort_by=price&sort_direction=desc'));
        $cheapest = collect($get('sort_by=price'))->keyBy('id');
        $this->assertSame([45.0, true, 10.0, false], [(float) $cheapest[$c->id]['list_price'], $cheapest[$c->id]['price_from'], (float) $cheapest[$b->id]['list_price'], $cheapest[$b->id]['price_from']]);
        $this->assertSame([$c->id], $ids('price_from=44&price_to=46'));

        \App\Apps\Shop\Models\ShopSiteSetting::query()->firstOrCreate([])->forceFill(['currencies' => ['EUR', 'CZK']])->save();
        $this->assertSame([$a->id, $c->id], $ids('currency=CZK&sort_by=price'));
        $this->assertSame(1100.0, (float) collect($get('currency=CZK'))->keyBy('id')[$c->id]['list_price']);

        $this->assertSame([$a->id], $ids('search=kod-a'));
        $this->assertSame([$c->id], $ids('search=VAR-77'));
        $this->getJson('/api/shop/public/products/1984')->assertOk()->assertJsonPath('data.id', $d->id)->assertJsonMissingPath('data.list_price');
        $this->getJson("/api/shop/public/products/{$a->id}")->assertOk()->assertJsonPath('data.id', $a->id);
    }

    /**
     * @description Stock check answers only available yes / no, per variant of the product,
     *   always the stock of now; unknown / inactive product and a foreign variant are not available; rate limited.
     * @input Product with variants V (1 pc) + Red (2 pcs) = 3 pcs; foreign variant W; unknown product; 15 + 1 calls.
     * @output quantity 3 true / 4 false; V 1 true / 2 false; W false; unknown and inactive false; after a sale false; 429.
     */
    public function test_check_stock(): void
    {
        $product = $this->product();
        $other = $this->product();
        $v = $this->variant($product, ['stock_quantity' => 1]);
        $this->variant($product, ['variant_name' => 'Red', 'stock_quantity' => 2]);
        $w = $this->variant($other, ['stock_quantity' => 50]);
        $check = fn (string $q) => $this->getJson("/api/shop/public/products/{$q}")->assertOk()->json('data.available');
        $this->assertTrue($check("{$product->id}/check-stock?quantity=3"));
        $this->assertFalse($check("{$product->id}/check-stock?quantity=4"));
        $this->assertTrue($check("{$product->id}/check-stock?quantity=1&variant_id={$v->id}"));
        $this->assertFalse($check("{$product->id}/check-stock?quantity=2&variant_id={$v->id}"));
        $this->assertFalse($check("{$product->id}/check-stock?quantity=1&variant_id={$w->id}"));
        $this->assertFalse($check('999/check-stock?quantity=0'));
        $this->assertFalse($check($this->product(['is_active' => false])->id . '/check-stock?quantity=1'));
        $v->update(['stock_quantity' => 0]);
        $this->assertFalse($check("{$product->id}/check-stock?quantity=3"));
        $this->getJson("/api/shop/public/products/{$product->id}/check-stock?quantity=1")->assertExactJson(['data' => ['available' => true]]);

        foreach (range(1, 6) as $i) {
            $this->getJson("/api/shop/public/products/{$product->id}/check-stock?quantity=1")->assertOk();
        }
        $this->getJson("/api/shop/public/products/{$product->id}/check-stock?quantity=1")->assertStatus(429);
    }

    /**
     * @description The storefront learns whether the accessibility statement is published - the footer and the sitemap link it only then.
     * @input Status and sitemap before and after publishing.
     * @output false, no address; true, /shop/accessibility.
     */
    public function test_accessibility_statement(): void
    {
        $this->getJson('/api/shop/public/status')->assertOk()->assertJsonPath('data.accessibility_statement', false);
        $this->assertNotContains('/shop/accessibility', (new \App\Apps\Shop\ShopApp())->sitemapPaths());
        $this->publishLegalDocument('accessibility');
        $this->getJson('/api/shop/public/status')->assertJsonPath('data.accessibility_statement', true);
        $this->assertContains('/shop/accessibility', (new \App\Apps\Shop\ShopApp())->sitemapPaths());
    }

    /**
     * @description Shipping and payment methods: only active ones in sort order; the payment
     *   gateway config is never public (the admin still gets it).
     * @input Shipping PPL (sort 2), Packeta (sort 1), inactive DPD; payments bank (config key), card, inactive COD.
     * @output Shipping [Packeta, PPL]; payments [bank, card] without 'config'.
     */
    public function test_shipping_and_payment_methods(): void
    {
        $this->shippingMethod(['sort_order' => 2]);
        $this->shippingMethod(['code' => 'packeta', 'name' => 'Packeta', 'sort_order' => 1]);
        $this->shippingMethod(['code' => 'dpd', 'name' => 'DPD', 'is_active' => false]);
        $this->paymentMethod(['sort_order' => 0]);
        $this->paymentMethod(['code' => 'card', 'name' => 'Card', 'sort_order' => 1]);
        $this->paymentMethod(['code' => 'cod', 'name' => 'COD', 'is_active' => false]);

        $this->getJson('/api/shop/public/shipping-methods')->assertOk()->assertJsonPath('data.*.name', ['Packeta', 'PPL'])->assertJsonMissingPath('data.0.base_price')->assertJsonMissingPath('data.0.created_at');
        $payments = $this->getJson('/api/shop/public/payment-methods')->assertOk()->assertJsonPath('data.*.code', ['bank_transfer', 'card'])->json('data');
        $this->assertSame(['id', 'code', 'name', 'description', 'image_url'], array_keys($payments[0]));
        $this->assertStringNotContainsString('secret-key', json_encode($payments));
    }

    /**
     * @description Public products show the stock capped at 99 (finding #26: no stock scraping)
     *   and no warning level; low stock stays exact; the admin sees the real values.
     * @input Product (warning level 10) with variants A 250 pcs and B 3 pcs (product = 253);
     *        public detail and list; admin detail.
     * @output Public product 99, variants 99 / 3, no stock_warning_level; admin 253, 250 / 3 and warning level 10.
     */
    public function test_public_stock_is_capped(): void
    {
        $product = $this->product(['name' => 'Bulk', 'stock_warning_level' => 10]);
        $this->variant($product, ['variant_name' => 'A', 'stock_quantity' => 250]);
        $this->variant($product, ['variant_name' => 'B', 'stock_quantity' => 3]);

        $json = $this->getJson("/api/shop/public/products/{$product->id}")->assertOk()->json('data');
        $this->assertSame([99, 99, 3], [$json['stock_quantity'], $json['variants'][0]['stock_quantity'], $json['variants'][1]['stock_quantity']]);
        $this->assertArrayNotHasKey('stock_warning_level', $json);
        $this->assertSame(99, $this->getJson('/api/shop/public/products')->json('data.0.stock_quantity'));

        $this->signIn($this->userWith(['shop-products-view']));
        $this->getJson("/api/shop/products/{$product->id}")->assertOk()->assertJsonPath('data.stock_quantity', 253)->assertJsonPath('data.stock_warning_level', 10)
            ->assertJsonPath('data.variants.0.stock_quantity', 250);
    }

    /**
     * @description A visitor searches word by word in any order and in the common Czech forms; codes and short words stay as they are.
     * @input "Hrnek modrý", "Tričko" with the variant "Modrá", "Robot"; the page in Czech and in English with "Blue mug".
     * @output The mug by "modré hrnky" and "hrnek s modrý"; the shirt by "modré tričko" and "triček"; no robot by "boty"; "mugs" only in English.
     */
    public function test_search_word_by_word(): void
    {
        $this->shopLanguages();
        $mug = $this->product(['name' => 'Hrnek modrý', 'description' => 's potiskem', 'translations' => ['name' => ['en' => 'Blue mug']]]);
        $shirt = $this->product(['name' => 'Tričko']);
        $this->variant($shirt, ['variant_name' => 'Modrá']);
        $this->product(['name' => 'Robot']);
        $found = fn (string $text, string $lang = 'cz') => array_column($this->getJson('/api/shop/public/products?' . http_build_query(['search' => $text, 'lang' => $lang]))->assertOk()->json('data'), 'id');

        foreach (['modrý hrnek', 'modré hrnky', 'hrnek s modrý', 'hrnk'] as $text) {
            $this->assertSame([$mug->id], $found($text), $text);
        }
        $this->assertSame([[$shirt->id], [$shirt->id]], [$found('modré tričko'), $found('triček')]);
        $this->assertSame([[], [], []], [$found('boty'), $found('hrnek Tričko'), $found('mugs')]);
        $this->assertSame([[$mug->id], [$mug->id]], [$found('mugs', 'en'), $found('mug blue', 'en')]);
    }

    /**
     * @description The categories shown in the e-shop are in the sitemap.
     * @input An empty category, a category with goods, a hidden one.
     * @output Only the ones the navigation shows.
     */
    public function test_categories_in_the_sitemap(): void
    {
        $mugs = $this->category(['name' => 'Mugs']);
        $this->product(['name' => 'Mug', 'category_id' => $mugs->id]);
        $hidden = $this->category(['name' => 'Hidden', 'is_active' => false]);
        $paths = (new \App\Apps\Shop\ShopApp())->sitemapPaths();
        $this->assertContains("/shop/catalog?category={$mugs->slug}", $paths);
        $this->assertNotContains("/shop/catalog?category={$hidden->slug}", $paths);
    }
}
