<?php

/**
 * @file RefusedFormsTest.php
 * @path api/tests/Apps/Shop/Feature/RefusedFormsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Forms the API refuses: a change made meanwhile by somebody else is not overwritten (edit_version), the answer tells which
 *   rule a field broke, a missing record has a code, and a variant without a price in a shown currency is reported.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopSiteSetting;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description What the API answers to a form it does not save.
 */
class RefusedFormsTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description The second of two people who opened the same record does not overwrite the first; the counter of uses is no change.
     */
    public function test_a_change_made_meanwhile_is_not_overwritten(): void
    {
        $this->signIn($this->userWith(['shop-coupons-view', 'shop-coupons-update']));
        $id = $this->coupon(['code' => 'JARO'])->id;
        $opened = $this->getJson("/api/shop/coupons/{$id}")->assertOk()->json('data.edit_version');
        $this->assertSame(32, strlen((string) $opened));
        $save = fn (float $value, array $more = []) => $this->putJson("/api/shop/coupons/{$id}", ['code' => 'JARO', 'discount_type' => 'percent', 'discount_value' => $value, 'applies_to' => 'all', 'is_active' => true] + $more);
        ShopCoupon::find($id)->forceFill(['usage_count' => 5])->save();

        $first = $save(20, ['edit_version' => $opened])->assertOk()->json('data.edit_version');
        $this->assertSame($first, $this->getJson("/api/shop/coupons/{$id}")->json('data.edit_version'));
        $save(5, ['edit_version' => $opened])->assertStatus(409)->assertJsonPath('error_code', 'RECORD_CHANGED');
        $this->assertSame(20.0, (float) ShopCoupon::find($id)->discount_value);
        // a client that sends no version, and the one that opened the record again
        $save(6)->assertOk();
        $save(7, ['edit_version' => $this->getJson("/api/shop/coupons/{$id}")->json('data.edit_version')])->assertOk();
    }

    /**
     * @description The rule and its limit come with the English message; a record that is gone has a code and names no class.
     */
    public function test_an_answer_tells_the_rule_and_the_missing_record(): void
    {
        $this->signIn($this->userWith(['shop-coupons-view', 'shop-coupons-create', 'shop-coupons-update']));
        $this->coupon(['code' => 'JARO']);
        $failed = $this->postJson('/api/shop/coupons', ['code' => 'JARO', 'discount_type' => 'percent', 'description' => str_repeat('x', 5000)])->assertStatus(422)->json('failed');
        $this->assertSame(['rule' => 'unique'], $failed['code']);
        $this->assertSame('required', $failed['discount_value']['rule']);
        $missing = $this->getJson('/api/shop/coupons/999')->assertStatus(404)->assertJsonPath('error_code', 'RECORD_NOT_FOUND');
        $this->assertStringNotContainsString('ShopCoupon', $missing->getContent());
    }

    /**
     * @description Only a variant with another euro price, in a shown currency the product has a price in, is reported.
     */
    public function test_a_variant_without_a_price_in_a_shown_currency_is_reported(): void
    {
        $this->signIn($this->userWith(['shop-products-view']));
        $product = $this->product(['is_active' => true], ['price_eur_with_vat' => 10, 'currency_prices' => ['CZK' => 250]]);
        $price = $this->variant($product, [], ['price_eur_with_vat' => 50])->prices;
        $found = fn () => $this->getJson('/api/shop/products?preset=variant_price_missing')->assertOk()->json('data.*.id');

        $this->assertSame([], $found());
        ShopSiteSetting::create(['currencies' => ['EUR', 'CZK'], 'default_currency' => 'EUR']);
        $this->assertSame([$product->id], $found());
        $price->update(['currency_prices' => ['CZK' => 1250]]);
        $this->assertSame([], $found());
        $price->update(['currency_prices' => null, 'price_eur_with_vat' => 10]);
        $this->assertSame([], $found());
    }
}
