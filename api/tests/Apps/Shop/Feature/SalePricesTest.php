<?php

/**
 * @file tests/Apps/Shop/Feature/SalePricesTest.php
 * @path Feature tests of the discounts of goods: the days they apply, the lowest price of the 30 days before them, the catalogue, the order.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopPriceLog;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopSiteSetting;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description Products with sale prices (SalePrices, ShopProductPrice, ListPrice).
 */
class SalePricesTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description A product offered for 100 EUR since 1 January 2027, signed in as its administrator.
     * @return ShopProduct
     */
    private function offered(): ShopProduct
    {
        $this->travelTo('2027-01-01 12:00:00');
        $this->signIn($this->userWith(['shop-products-view', 'shop-products-update', 'shop-orders-view']));

        return $this->product(['name' => 'Lamp'], ['price_eur_with_vat' => 100]);
    }

    /**
     * @description Saves the prices through the API.
     * @param ShopProduct $product Product.
     * @param array<string, mixed> $prices Prices.
     * @return \Illuminate\Testing\TestResponse
     */
    private function save(ShopProduct $product, array $prices)
    {
        return $this->putJson("/api/shop/products/{$product->id}", ['name' => $product->name, 'is_active' => true, 'category_id' => $product->category_id, 'prices' => $prices + ['vat_rate' => 21, 'price_eur_with_vat' => 100]]);
    }

    /**
     * @description What the visitor sees: the price and the discount.
     * @param ShopProduct $product Product.
     * @return array{0: float, 1: array<string, mixed>|null}
     */
    private function shown(ShopProduct $product): array
    {
        $prices = $this->getJson("/api/shop/public/products/{$product->id}")->assertOk()->json('data.prices');

        return [(float) $prices['price_with_vat'], $prices['sale'] ? [(float) $prices['sale']['reference'], $prices['sale']['percent'], $prices['sale']['until']] : null];
    }

    /**
     * @description The sale applies on its days (of the installation) and only then.
     * @input 80 EUR from 10 to 12 February; seen on 9 February at 23:59, 10 at 0:00, 12 at 23:59 and 13 at 0:00 (Prague); the cart on the 10th.
     * @output 100, 80 with 20 % from 100 until the 12th, 80, 100; the price without VAT 66.12; the line for 80.
     */
    public function test_days_of_a_sale(): void
    {
        $product = $this->offered();
        $this->travelTo('2027-02-05 10:00:00');
        $this->save($product, ['sale_price_eur' => 80, 'sale_from' => '2027-02-10', 'sale_to' => '2027-02-12'])->assertOk()
            ->assertJsonPath('data.prices.sale_from', '2027-02-10')->assertJsonPath('data.prices.sale_to', '2027-02-12')->assertJsonPath('data.prices.on_sale', false)
            ->assertJsonPath('data.prices.sale_reference.EUR', 100);
        $sale = [80.0, [100.0, 20, '2027-02-12']];
        foreach (['2027-02-09 22:59:59' => [100.0, null], '2027-02-09 23:00:00' => $sale, '2027-02-12 22:59:59' => $sale, '2027-02-12 23:00:00' => [100.0, null]] as $time => $expected) {
            $this->travelTo($time);
            $this->assertSame($expected, $this->shown($product), $time);
        }

        $this->travelTo('2027-02-10 12:00:00');
        $this->getJson("/api/shop/public/products/{$product->id}")->assertJsonPath('data.prices.price_without_vat', 66.12);
        $this->postJson('/api/shop/checkout/quote', ['items' => [['product_id' => $product->id, 'quantity' => 2]]])->assertOk()
            ->assertJsonPath('data.lines.0.unit_price', 80)->assertJsonPath('data.lines.0.price_without_vat', 66.12)->assertJsonPath('data.totals.total_amount', 160);
        $this->getJson('/api/shop/orders/goods')->assertJsonPath('data.0.prices.price_eur_with_vat', 80);
    }

    /**
     * @description The percentage counts from the lowest price of the 30 days before the discount, not from the last one.
     * @input 90 EUR on 20 January, 100 again on 25 January; a sale for 81 on 1 February; the same on 1 March in another product's life: raised to 120 before.
     * @output 10 % from 90; no announced discount for a sale price that is not lower than the lowest one.
     */
    public function test_lowest_price_of_30_days(): void
    {
        $product = $this->offered();
        $this->travelTo('2027-01-20 10:00:00');
        $this->save($product, ['price_eur_with_vat' => 90]);
        $this->travelTo('2027-01-25 10:00:00');
        $this->save($product, []);
        $this->travelTo('2027-02-01 10:00:00');
        $this->save($product, ['sale_price_eur' => 81]);
        $this->assertSame([81.0, [90.0, 10, null]], $this->shown($product));
        $this->save($product, ['price_eur_with_vat' => 130, 'sale_price_eur' => 95]);
        $this->travel(1)->hours();
        $this->assertSame([95.0, null], $this->shown($product));

        // A price older than 30 days does not count any more.
        $this->save($product, ['sale_price_eur' => null]);
        $this->travelTo('2027-05-01 10:00:00');
        $this->save($product, ['sale_price_eur' => 75]);
        $this->assertSame([75.0, [100.0, 25, null]], $this->shown($product));
    }

    /**
     * @description A discount that grows step by step keeps the price before its first step; a new sale after a pause counts the last one too.
     * @input 80, a week later 70, a week later 60; ended; a day later 65; 60 raised to 62 in a running sale.
     * @output 20, 30, 40 % from 100; then 60 is the lowest price - no discount; the same after the raise.
     */
    public function test_growing_discount(): void
    {
        $product = $this->offered();
        foreach (['2027-02-01' => [80, 20], '2027-02-08' => [70, 30], '2027-02-15' => [60, 40]] as $day => [$price, $percent]) {
            $this->travelTo("{$day} 10:00:00");
            $this->save($product, ['sale_price_eur' => $price]);
            $this->assertSame([(float) $price, [100.0, $percent, null]], $this->shown($product), $day);
        }
        $this->travelTo('2027-02-20 10:00:00');
        $this->save($product, ['sale_price_eur' => 62]);
        $this->assertSame([62.0, null], $this->shown($product));

        $this->travelTo('2027-02-21 10:00:00');
        $this->save($product, ['sale_price_eur' => null]);
        $this->assertSame([100.0, null], $this->shown($product));
        $this->travelTo('2027-02-22 10:00:00');
        $this->save($product, ['sale_price_eur' => 65]);
        $this->assertSame([65.0, null], $this->shown($product));
    }

    /**
     * @description Only prices the goods were offered for count: a product switched off, or a new one, has none.
     * @input Switched off with 50 EUR for a week, then on again with 100 and a sale for 80; a new product with a sale from the start.
     * @output 20 % from 100; the price without an announced discount.
     */
    public function test_only_offered_prices_count(): void
    {
        $product = $this->offered();
        $this->travelTo('2027-01-10 10:00:00');
        $product->update(['is_active' => false]);
        $this->travel(1)->hours();
        $this->save($product, ['price_eur_with_vat' => 50]);
        $product->fresh()->update(['is_active' => false]);
        $this->travelTo('2027-01-17 10:00:00');
        $this->save($product, ['sale_price_eur' => 80]);
        $this->assertSame([80.0, [100.0, 20, null]], $this->shown($product));

        $new = $this->product(['name' => 'New'], ['price_eur_with_vat' => 100, 'sale_price_eur' => 80]);
        $this->travel(1)->days();
        $this->assertSame([80.0, null], $this->shown($new));
        $this->assertFalse(ShopPriceLog::where('product_id', $product->id)->where('valid_from', '2027-01-10 10:00:00')->sole()->offered);
    }

    /**
     * @description The catalogue shows, filters and sorts by the sale price and tells the discount of the cheapest variant; every currency has
     *   its own sale price.
     * @input Lamp 100; mug with variants 50 and 60 (sale 45), prices in CZK, a sale only in EUR.
     * @output Mug from 45 with 25 % from 60 first; found up to 46; in CZK 1500 without a discount.
     */
    public function test_catalogue_variants_and_currencies(): void
    {
        ShopSiteSetting::create(['is_shop_active' => true, 'currencies' => ['EUR', 'CZK'], 'default_currency' => 'EUR']);
        $lamp = $this->offered();
        $mug = $this->product(['name' => 'Mug'], ['price_eur_with_vat' => 50, 'currency_prices' => ['CZK' => 1300]]);
        $this->variant($mug, ['variant_name' => 'Small'], ['price_eur_with_vat' => 50, 'currency_prices' => ['CZK' => 1300]]);
        $big = $this->variant($mug, ['variant_name' => 'Big'], ['price_eur_with_vat' => 60, 'currency_prices' => ['CZK' => 1500]]);
        $this->travelTo('2027-02-01 10:00:00');
        ShopProductPrice::where('variant_id', $big->id)->sole()->update(['sale_price_eur' => 45]);

        $list = fn (string $query) => $this->getJson("/api/shop/public/products?{$query}")->assertOk()->json('data');
        $rows = $list('sort_by=price&sort_direction=asc');
        $this->assertSame([$mug->id, $lamp->id], array_column($rows, 'id'));
        $this->assertEquals([45, true, ['reference' => 60, 'percent' => 25, 'until' => null], null], [$rows[0]['list_price'], $rows[0]['price_from'], $rows[0]['list_sale'], $rows[1]['list_sale']]);
        $this->assertArrayNotHasKey('variants', $rows[0]);
        $this->assertSame([$mug->id], array_column($list('price_to=46'), 'id'));
        $this->assertEquals([1300, null], [$list('currency=CZK')[0]['list_price'], $list('currency=CZK')[0]['list_sale']]);
        $this->getJson("/api/shop/public/products/{$mug->id}")->assertJsonPath('data.variants.1.prices.sale.percent', 25)->assertJsonPath('data.variants.0.prices.sale', null);
    }

    /**
     * @description Wrong sales are refused, a saving without the sale fields (an older page) keeps the stored sale; the days go to the variants.
     * @input Sale price as high as the regular one, in CZK without a regular one, wrong days; saving without the fields; a variant with a sale.
     * @output 422 ×4; still 80; the variant with the days of the product.
     */
    public function test_rules(): void
    {
        $product = $this->offered();
        $this->save($product, ['sale_price_eur' => 100])->assertStatus(422)->assertJsonValidationErrors(['prices.sale_price_eur']);
        $this->save($product, ['sale_currency_prices' => ['CZK' => 10]])->assertStatus(422)->assertJsonValidationErrors(['prices.sale_currency_prices.CZK']);
        $this->save($product, ['sale_price_eur' => 80, 'sale_from' => '2027-02-02', 'sale_to' => '2027-02-01'])->assertStatus(422)->assertJsonValidationErrors(['prices.sale_to']);
        $this->save($product, ['sale_price_eur' => 80, 'sale_from' => 'soon'])->assertStatus(422)->assertJsonValidationErrors(['prices.sale_from']);

        $this->save($product, ['sale_price_eur' => 80])->assertOk();
        $this->save($product, [])->assertOk()->assertJsonPath('data.prices.sale_price_eur', 80);

        $this->putJson("/api/shop/products/{$product->id}", ['name' => 'Lamp', 'is_active' => true, 'category_id' => $product->category_id, 'split_confirmed' => true,
            'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 100, 'sale_price_eur' => '', 'sale_from' => '2027-03-01', 'sale_to' => '2027-03-05'],
            'variants' => [['variant_name' => 'Red', 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 100, 'sale_price_eur' => 70]]]])->assertOk()
            ->assertJsonPath('data.prices.sale_price_eur', null)->assertJsonPath('data.prices.sale_from', null)
            ->assertJsonPath('data.variants.0.prices.sale_from', '2027-03-01')->assertJsonPath('data.variants.0.prices.sale_to', '2027-03-05');
    }
}
