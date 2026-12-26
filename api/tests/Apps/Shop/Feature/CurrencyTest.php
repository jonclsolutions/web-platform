<?php

/**
 * @file CurrencyTest.php
 * @path api/tests/Apps/Shop/Feature/CurrencyTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the currencies of the e-shop: what the administrator offers, prices entered by
 *   hand, the catalogue, the cart and the order in a currency, sums by currency.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures, Tests\Support\CommonFixtures (captcha).
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description Nothing is converted: without a price in a currency a thing is not offered in it.
 */
class CurrencyTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description Switches currencies on, the first one is the default.
     * @param string ...$currencies Currency codes.
     * @return void
     */
    private function offer(string ...$currencies): void
    {
        ShopSiteSetting::query()->delete();
        ShopSiteSetting::create(['is_shop_active' => true, 'currencies' => $currencies, 'default_currency' => $currencies[0]]);
    }

    /**
     * @description The administrator ticks the currencies; the default one must be one of them and visitors get it
     *   first.
     * @input nothing set; no permission; PUT CZK + EUR with the default CZK; the default PLN; an unknown code; none.
     * @output EUR; 403; saved, public list [CZK, EUR], log; 422 ×3.
     */
    public function test_settings_of_the_sale(): void
    {
        $this->getJson('/api/shop/public/settings')->assertJsonPath('data.currencies', ['EUR']);
        $this->signIn($this->user());
        $this->getJson('/api/shop/settings/sales')->assertStatus(403);
        $this->getJson('/api/shop/settings/currencies')->assertStatus(403);

        $this->signIn($this->userWith(['view-eshop', 'shop-sales-settings-view', 'shop-sales-settings-update']));
        $this->getJson('/api/shop/settings/sales')->assertOk()->assertJsonPath('data.default_currency', 'EUR')->assertJsonPath('data.supported_currencies.1', 'CZK');
        $save = fn (array $body) => $this->putJson('/api/shop/settings/sales', $body);
        $save(['currencies' => ['EUR', 'CZK'], 'default_currency' => 'CZK'])->assertOk()->assertJsonPath('data.currencies', ['CZK', 'EUR']);
        $this->assertShopLog('update', 'settings of the sale: EUR, CZK');
        $this->getJson('/api/shop/public/settings')->assertJsonPath('data.currencies', ['CZK', 'EUR']);
        $this->getJson('/api/shop/settings/currencies')->assertJsonPath('data.currencies', ['CZK', 'EUR']);
        $save(['currencies' => ['EUR'], 'default_currency' => 'PLN'])->assertStatus(422);
        $save(['currencies' => ['USD'], 'default_currency' => 'USD'])->assertStatus(422);
        $save(['currencies' => [], 'default_currency' => 'EUR'])->assertStatus(422);
    }

    /**
     * @description The storefront sees only the prices of its currency; what has none is not in the catalogue and
     *   has no price in the detail; a currency that is not offered gives the default one.
     * @input CZK (default) + EUR; A 121 EUR / 2 990 CZK with a variant without own CZK price, B only in EUR; currency CZK, EUR, USD, none;
     *   price_from 3000 in CZK.
     * @output [A] 2990 (2471.07 without VAT) in CZK; [A, B] in EUR; USD / none = CZK; empty; variant without a price; B null in CZK;
     *   the administration sees all prices.
     */
    public function test_catalogue_in_a_currency(): void
    {
        $this->offer('CZK', 'EUR');
        $a = $this->product(['name' => 'A'], ['currency_prices' => ['CZK' => 2990, 'PLN' => '']]);
        $this->variant($a, [], []);
        $b = $this->product(['name' => 'B']);
        $list = fn (string $query) => $this->getJson("/api/shop/public/products?sort_by=id&sort_direction=asc&{$query}")->assertOk()->json('data');

        $this->assertSame([$a->id], array_column($list('currency=CZK'), 'id'));
        $this->assertEquals(['currency' => 'CZK', 'vat_rate' => 21, 'price_with_vat' => 2990, 'price_without_vat' => 2471.07, 'sale' => null], $list('')[0]['prices']);
        $this->assertSame([$a->id, $b->id], array_column($list('currency=EUR'), 'id'));
        $this->assertSame('CZK', $list('currency=USD')[0]['prices']['currency']);
        $this->assertSame([], $list('currency=CZK&price_from=3000'));
        $this->getJson("/api/shop/public/products/{$a->id}")->assertJsonPath('data.variants.0.prices', null);
        $this->getJson("/api/shop/public/products/{$b->id}?currency=CZK")->assertOk()->assertJsonPath('data.prices', null);

        $this->signIn($this->userWith(['shop-products-view']));
        $this->getJson("/api/shop/products/{$a->id}")->assertJsonPath('data.prices.currency_prices', ['CZK' => 2990])->assertJsonPath('data.prices.price_eur_with_vat', 121);
    }

    /**
     * @description Cart and order in CZK: goods, shipping, free shipping, fees and coupons by their CZK amounts; methods and
     *   coupons without them are not offered; the order, its e-mail and the edited order stay in CZK.
     * @input 2 × 2 990 CZK; PPL 99 CZK (free from 10 000, COD 30), GLS without a CZK price, store pickup free; COD fee 20 CZK, SEPA only EUR,
     *   transfer; coupons 200 CZK, fixed without CZK, minimum without CZK.
     * @output offered PPL + store, transfer + COD; 5980 − 200 + 99 + 50 = 5929; other_currency ×2; order CZK, "5 929,00 Kč"; 422 for GLS / SEPA / PLN;
     *   the edit keeps CZK.
     */
    public function test_order_in_a_currency(): void
    {
        Mail::fake();
        $this->fakeCaptcha();
        $this->offer('CZK', 'EUR');
        $line = [['product_id' => $this->product([], ['currency_prices' => ['CZK' => 2990]])->id, 'quantity' => 2]];
        $ppl = $this->shippingMethod(['allows_cod' => true, 'cod_price' => 2, 'free_shipping_threshold' => 400, 'currency_prices' => ['CZK' => ['base_price' => 99, 'cod_price' => 30, 'free_shipping_threshold' => 10000]]]);
        $gls = $this->shippingMethod(['code' => 'gls']);
        $store = $this->shippingMethod(['code' => 'store', 'shipping_type' => 'store', 'base_price' => 0]);
        $transfer = $this->paymentMethod(['code' => 'bank_transfer_cz']);
        $sepa = $this->paymentMethod(['code' => 'bank_transfer_sepa', 'currencies' => ['EUR']]);
        $cod = $this->paymentMethod(['code' => 'cash_on_delivery', 'price' => 1, 'currency_prices' => ['CZK' => 20]]);
        $this->coupon(['code' => 'CZK200', 'discount_type' => 'fixed', 'discount_value' => 8, 'currency_prices' => ['CZK' => ['discount_value' => 200]]]);
        $this->coupon(['code' => 'EURONLY', 'discount_type' => 'fixed', 'discount_value' => 8]);
        $this->coupon(['code' => 'MINEUR', 'min_order_amount' => 10]);
        $quote = fn (array $body) => $this->postJson('/api/shop/checkout/quote', $body + ['items' => $line])->assertOk()->json('data');

        $data = $quote(['shipping_method_id' => $ppl->id, 'payment_method_id' => $cod->id, 'coupon_code' => 'CZK200']);
        $this->assertSame(['CZK', [$ppl->id, $store->id], [$transfer->id, $cod->id]], [$data['currency'], array_column($data['shipping_methods'], 'id'), array_column($data['payment_methods'], 'id')]);
        $this->assertEquals([99, 4220, 50], [$data['shipping_methods'][0]['price'], $data['shipping_methods'][0]['missing_to_free'], $data['payment_methods'][1]['fee']]);
        $this->assertEquals([5980, 200, 99, 50, 5929], array_values(array_diff_key($data['totals'], ['tax_amount' => 1, 'rounding_amount' => 1])));
        $this->assertEquals(0, $data['totals']['rounding_amount']);
        $this->assertSame(['other_currency', 'other_currency'], [$quote(['coupon_code' => 'EURONLY'])['coupon']['problem'], $quote(['coupon_code' => 'MINEUR'])['coupon']['problem']]);
        $this->assertSame('EUR', $quote(['currency' => 'EUR'])['currency']);

        $send = function (array $body) use ($line) {
            $this->travel(61)->seconds();

            return $this->postJson('/api/shop/checkout/create-order', $body + [
                'email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222', 'address' => 'Main 1', 'city' => 'Praha', 'postal_code' => '11000',
                'country' => 'CZ', 'items' => $line, 'terms_accepted' => true, 'currency' => 'CZK', 'total_amount' => 5929,
            ] + $this->captcha());
        };
        $send(['shipping_method_id' => $gls->id, 'payment_method_id' => $transfer->id])->assertStatus(422)->assertJsonValidationErrors(['shipping_method_id']);
        $send(['shipping_method_id' => $ppl->id, 'payment_method_id' => $sepa->id])->assertStatus(422)->assertJsonValidationErrors(['payment_method_id']);
        $send(['shipping_method_id' => $ppl->id, 'payment_method_id' => $cod->id, 'currency' => 'PLN'])->assertStatus(422)->assertJsonValidationErrors(['currency']);
        $id = $send(['shipping_method_id' => $ppl->id, 'payment_method_id' => $cod->id, 'coupon_code' => 'CZK200'])->assertCreated()
            ->assertJsonPath('data.currency', 'CZK')->assertJsonPath('data.final_amount', 5929)->assertJsonPath('data.discount_amount', 200)->json('data.id');
        Mail::assertQueued(ShopOrderConfirmation::class, function (ShopOrderConfirmation $mail) {
            $html = str_replace("\u{00A0}", ' ', $mail->render());
            $this->assertStringContainsString('5 929,00 Kč', $html);
            $this->assertStringNotContainsString('€', $html);

            return true;
        });

        $this->signIn($this->userWith(['shop-orders-update', 'shop-orders-view']));
        $this->putJson("/api/shop/orders/{$id}", ['shipping_method_id' => $store->id])->assertStatus(422)->assertJsonValidationErrors(['payment_method_id']); // no cash on delivery there
        $this->putJson("/api/shop/orders/{$id}", ['shipping_method_id' => $store->id, 'payment_method_id' => $transfer->id])->assertOk()->assertJsonPath('data.currency', 'CZK')
            ->assertJsonPath('data.shipping_amount', 0)->assertJsonPath('data.payment_fee', 0)->assertJsonPath('data.final_amount', 5780);
        $this->assertSame([$id], array_column($this->getJson('/api/shop/orders?currency=CZK')->json('data'), 'id'));
    }

    /**
     * @description Sums of different currencies are never added together: the customer and the dashboard have them
     *   side by side.
     * @input Orders of a customer: 105 EUR and 1 000 CZK (shipping 5 / 100), both delivered and paid; the default currency CZK.
     * @output spent EUR 100, CZK 900, total_spent 100; dashboard revenue in CZK 1000, revenue_eur 105.
     */
    public function test_sums_by_currency(): void
    {
        $this->offer('CZK', 'EUR');
        $customer = $this->customer();
        $this->order($customer, ['status' => 'delivered', 'payment_status' => 'paid', 'final_amount' => 105, 'shipping_amount' => 5]);
        $this->order($customer, ['status' => 'delivered', 'payment_status' => 'paid', 'currency' => 'CZK', 'final_amount' => 1000, 'shipping_amount' => 100]);
        $customer->recalculateTotalSpent();
        $this->assertEquals([100, ['EUR' => 100, 'CZK' => 900]], [$customer->fresh()->total_spent, $customer->fresh()->spent_by_currency]);

        $this->signIn($this->userWith(['view-eshop', 'shop-view-dashboard', 'shop-orders-view', 'shop-customers-view']));
        $this->getJson("/api/shop/customers/{$customer->id}")->assertJsonPath('data.spent_by_currency.CZK', 900);
        $trends = collect($this->getJson('/api/core/dashboard/trends?module=shop&range=1m')->assertOk()->json('data.metrics'))->keyBy('key');
        $this->assertSame(['CZK', 'EUR'], [$trends['revenue']['currency'], $trends['revenue_eur']['currency']]);
        $this->assertEquals([1000, 105], [$trends['revenue']['current_sum'], $trends['revenue_eur']['current_sum']]);
    }

    /**
     * @description Prices in other currencies are saved with products, methods and coupons; empty ones are not stored,
     *   the base currency and unknown codes are refused there.
     * @input Payment COD with CZK 20 and an empty PLN; EUR / USD keys; shipping with CZK amounts; the coupon as well.
     * @output only CZK stored; 422; stored.
     */
    public function test_prices_are_saved_by_hand(): void
    {
        $this->signIn($this->userWith(['shop-payment-methods-update', 'shop-shipping-methods-update', 'shop-coupons-update']));
        $cod = $this->paymentMethod(['code' => 'cash_on_delivery']);
        $payment = fn (array $prices) => $this->putJson("/api/shop/payment_methods/{$cod->id}", ['name' => 'COD', 'price' => 1, 'variable_symbol_type' => 'none', 'currencies' => ['CZK', 'EUR'], 'currency_prices' => $prices]);
        $payment(['CZK' => 20, 'PLN' => null])->assertOk()->assertJsonPath('data.currency_prices', ['CZK' => 20])->assertJsonPath('data.currencies', ['CZK', 'EUR']);
        $payment(['EUR' => 20])->assertStatus(422);
        $payment(['USD' => 20])->assertStatus(422);

        $ppl = $this->shippingMethod();
        $this->putJson("/api/shop/shipping_methods/{$ppl->id}", ['code' => 'ppl', 'name' => 'PPL', 'shipping_type' => 'address', 'countries' => ['CZ'], 'base_price' => 5,
            'currency_prices' => ['CZK' => ['base_price' => 99, 'cod_price' => null]]])->assertOk()->assertJsonPath('data.currency_prices', ['CZK' => ['base_price' => 99]]);
        $coupon = $this->coupon();
        $this->putJson("/api/shop/coupons/{$coupon->id}", ['code' => 'SAVE10', 'discount_type' => 'fixed', 'discount_value' => 5, 'applies_to' => 'all', 'is_active' => true,
            'currency_prices' => ['CZK' => ['discount_value' => 100, 'min_order_amount' => 500]]])->assertOk()->assertJsonPath('data.currency_prices.CZK.min_order_amount', 500);
    }
}
