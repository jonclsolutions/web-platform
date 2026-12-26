<?php

/**
 * @file UnitPriceTest.php
 * @path api/tests/Apps/Shop/Feature/UnitPriceTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the price of a unit (UnitPrice): the form of a product, the catalogue and the detail of the storefront.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Support\UnitPrice;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description Fields unit_code and unit_quantity.
 */
class UnitPriceTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description The unit and the contents are saved, a variant may have its own contents; the catalogue tells the contents of the package whose price it shows.
     * @input Shampoo per 100 ml, 250 ml: 250 ml for 121, variant 500 ml for 90 (cheaper), variant without contents; an unknown unit, zero contents.
     * @output saved; list 500, detail 250 with the variants 500 and null; 422 ×2; the same units as in the storefront.
     */
    public function test_contents_of_a_package(): void
    {
        $product = $this->product(['name' => 'Shampoo']);
        $big = $this->variant($product, ['variant_name' => 'Big'], ['price_eur_with_vat' => 90]);
        $other = $this->variant($product, ['variant_name' => 'Other'], ['price_eur_with_vat' => 121]);
        $this->signIn($this->userWith(['shop-products-view', 'shop-products-update']));
        $url = "/api/shop/products/{$product->id}";
        $body = ['name' => 'Shampoo', 'is_active' => true, 'category_id' => $product->category_id, 'category_ids' => [$product->category_id], 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 121], 'unit_code' => '100ml', 'unit_quantity' => 250,
            'variants' => [['id' => $big->id, 'variant_name' => 'Big', 'unit_quantity' => 500, 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 90]], ['id' => $other->id, 'variant_name' => 'Other', 'unit_quantity' => null, 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 121]]]];
        $this->putJson($url, $body)->assertOk()->assertJsonPath('data.unit_code', '100ml')->assertJsonPath('data.unit_quantity', 250);

        $this->getJson('/api/shop/public/products')->assertOk()->assertJsonPath('data.0.unit_code', '100ml')->assertJsonPath('data.0.unit_quantity', 500);
        $this->getJson("/api/shop/public/products/{$product->slug}")->assertJsonPath('data.unit_quantity', 250)->assertJsonPath('data.variants.0.unit_quantity', 500)->assertJsonPath('data.variants.1.unit_quantity', null);
        $this->putJson($url, ['unit_code' => 'x'] + $body)->assertStatus(422)->assertJsonValidationErrors(['unit_code']);
        $this->putJson($url, ['unit_quantity' => 0] + $body)->assertStatus(422)->assertJsonValidationErrors(['unit_quantity']);

        $storefront = file_get_contents(base_path('../erp/src/app/apps/shop/public/components/unit-price.ts'));
        foreach (UnitPrice::UNITS as $unit => $size) {
            $this->assertMatchesRegularExpression("/'?" . preg_quote((string) $unit, '/') . "'?: {$size}[,\s]/", $storefront);
        }
    }
}
