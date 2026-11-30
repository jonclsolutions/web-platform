<?php

/**
 * @file InputRobustnessTest.php
 * @path api/tests/Apps/Shop/Feature/InputRobustnessTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Regression tests of the e-shop part of the security audit 2026-11-30 (R-01): input
 *   of the wrong type is answered 4xx, never 500 - a list in the query of the storefront, a text
 *   page size of the admin lists, a number as the start date of a coupon, a list as the IČO / the
 *   product name / an id checked by `exists`.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers), ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description Wrong-type input of the e-shop API.
 */
class InputRobustnessTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description The public catalogue refuses a list in the query; the admin list takes any
     *   page size and keeps it between 1 and 100.
     * @input GET public products ?search[]=x; check-stock ?variant_id[a]=b; admin products
     *   per_page=abc / 100000 / -5.
     * @output 422 ×2; 200 with meta.per_page 15 / 100 / 1.
     */
    public function test_query_lists_and_page_sizes(): void
    {
        $product = $this->product();
        $this->getJson('/api/shop/public/products?search[]=x')->assertStatus(422)->assertJsonValidationErrors(['search']);
        $this->getJson("/api/shop/public/products/{$product->id}/check-stock?variant_id[a]=b")->assertStatus(422);

        $this->signIn($this->userWith(['shop-products-view']));
        $this->getJson('/api/shop/products?per_page=abc')->assertOk()->assertJsonPath('meta.per_page', 15);
        $this->getJson('/api/shop/products?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson('/api/shop/products?per_page=-5')->assertOk()->assertJsonPath('meta.per_page', 1);
    }

    /**
     * @description Bodies of the wrong type are validation errors.
     * @input Coupon with valid_from 1e308 + a valid valid_until; customer with ico [x] / dic {a};
     *   product with name [x]; order with payment_method_id [[1]].
     * @output 422 valid_from; 422 ico, dic; 422 name; 422 payment_method_id.
     */
    public function test_bodies_of_the_wrong_type(): void
    {
        $this->signIn($this->userWith(['shop-coupons-create', 'shop-customers-create', 'shop-products-create', 'shop-orders-create']));

        $this->postJson('/api/shop/coupons', [
            'code' => 'WINTER', 'discount_type' => 'fixed', 'discount_value' => 5, 'applies_to' => 'all', 'is_active' => 'true',
            'valid_from' => 1e308, 'valid_until' => '2026-12-01',
        ])->assertStatus(422)->assertJsonValidationErrors(['valid_from']);

        $this->postJson('/api/shop/customers', ['email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'ico' => ['x'], 'dic' => ['a' => 1]])
            ->assertStatus(422)->assertJsonValidationErrors(['ico', 'dic']);

        $this->postJson('/api/shop/products', ['name' => ['x']])->assertStatus(422)->assertJsonValidationErrors(['name']);

        $this->postJson('/api/shop/orders', ['payment_method_id' => [[1]]])->assertStatus(422)->assertJsonValidationErrors(['payment_method_id']);
    }
}
