<?php

/**
 * @file CartQuoteTest.php
 * @path api/tests/Apps/Shop/Feature/CartQuoteTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the price of the cart in the checkout (POST shop/checkout/quote) and of
 *   the rules it shares with the created order: offered shipping and payment methods and their
 *   combinations, free shipping, fees, pickup point, coupons for chosen goods (shop audit
 *   2026-12-24, N-05 - N-09, O-11, D-03).
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures, Tests\Support\CommonFixtures (captcha).
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Http\Controllers\ShopCheckoutController;
use App\Apps\Shop\Models\ShopOrder;
use Illuminate\Testing\TestResponse;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description The preview and the order must always come to the same price.
 */
class CartQuoteTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description Asks for the price of a cart.
     * @param array<int, array<string, mixed>> $items Cart lines.
     * @param array<string, mixed> $body Other fields.
     * @return TestResponse
     */
    private function quote(array $items, array $body = []): TestResponse
    {
        return $this->postJson('/api/shop/checkout/quote', ['items' => $items] + $body);
    }

    /**
     * @description Creates an order; the total shown to the buyer is the one of the quote.
     * @param array<int, array<string, mixed>> $items Cart lines.
     * @param array<string, mixed> $body Other fields.
     * @return TestResponse
     */
    private function placeOrder(array $items, array $body): TestResponse
    {
        $this->travel(61)->seconds();

        return $this->postJson('/api/shop/checkout/create-order', $body + [
            'email' => 'jan' . random_int(1, 99999) . '@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222', 'address' => 'Main 1',
            'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ', 'items' => $items, 'terms_accepted' => true,
            'total_amount' => $this->quote($items, $body)->json('data.totals.final_amount') ?? 0,
        ] + $this->captcha());
    }

    /**
     * @description The amounts of the cart: catalogue prices, discount, shipping and VAT by rate with the
     *   shipping split between the rates; nothing is stored.
     * @input 2 × 121 EUR at 21 % + 1 × 112 EUR at 12 %, coupon SAVE10, shipping 5 EUR.
     * @output goods 354, discount 35.40, shipping 5, final 323.60; VAT 21 % and 12 %; no order, coupon unused.
     */
    public function test_amounts(): void
    {
        $a = $this->product();
        $b = $this->product([], ['vat_rate' => 12, 'price_eur_with_vat' => 112, 'price_eur_without_vat' => 100]);
        $coupon = $this->coupon();
        $shipping = $this->shippingMethod();
        $payment = $this->paymentMethod();

        $data = $this->quote([['product_id' => $a->id, 'quantity' => 2], ['product_id' => $b->id, 'quantity' => 1]], ['coupon_code' => 'SAVE10', 'country' => 'CZ'])->assertOk()->json('data');

        $this->assertEquals(['total_amount' => 354, 'discount_amount' => 35.4, 'tax_amount' => 49.36, 'shipping_amount' => 5, 'payment_fee' => 0, 'final_amount' => 323.6], $data['totals']);
        $this->assertEquals([21, 12], array_column($data['vat'], 'rate'));
        $this->assertEqualsWithDelta(49.36, array_sum(array_column($data['vat'], 'vat')), 0.001);
        $this->assertEquals([$shipping->id, $payment->id], [$data['shipping_method_id'], $data['payment_method_id']]);
        $this->assertNull($data['coupon']['problem']);
        $this->assertSame([0, 0], [ShopOrder::count(), $coupon->fresh()->usage_count]);
    }

    /**
     * @description A line that cannot be ordered is marked and the others are priced.
     * @input An inactive product; a product with variants without a choice; 11 pcs of 10; no price; a good line.
     * @output unavailable, choose_variant, out_of_stock, no_price, null; 422 without items.
     */
    public function test_problems_of_the_lines(): void
    {
        $off = $this->product();
        $off->update(['is_active' => false]);
        $withVariants = $this->product();
        $this->variant($withVariants);
        $few = $this->product();
        $free = $this->product([], null);
        $good = $this->product();
        $items = array_map(fn ($p, $q) => ['product_id' => $p->id, 'quantity' => $q], [$off, $withVariants, $few, $free, $good], [1, 1, 11, 1, 1]);

        $this->assertSame(['unavailable', 'choose_variant', 'out_of_stock', 'no_price', null], array_column($this->quote($items)->assertOk()->json('data.lines'), 'problem'));
        $this->quote([])->assertStatus(422);
    }

    /**
     * @description Only what is offered now can be ordered (N-05) and only combinations that make sense
     *   (N-06): cash only for a pickup in the store, cash on delivery only with a carrier that
     *   collects it. The quote offers exactly what the order accepts.
     * @input Store pickup, a carrier with and one without cash on delivery; transfer, cash, cash on delivery; an
     *   inactive and a trashed method of both kinds.
     * @output Offered payments: store = transfer + cash, carrier with COD = transfer + COD, the other = transfer; the
     *   order 201 for the offered ones, 422 payment_method_id for the rest; 422 for inactive / trashed methods.
     */
    public function test_offered_methods_and_their_combinations(): void
    {
        $this->fakeCaptcha();
        $line = [['product_id' => $this->product(['stock_quantity' => 50])->id, 'quantity' => 1]];
        $shippings = [
            'store' => $this->shippingMethod(['code' => 'local_pickup', 'shipping_type' => 'store', 'base_price' => 0]),
            'cod'   => $this->shippingMethod(['code' => 'ppl', 'allows_cod' => true]),
            'plain' => $this->shippingMethod(['code' => 'gls']),
        ];
        $payments = [
            'transfer' => $this->paymentMethod(['code' => 'bank_transfer_cz']),
            'cash'     => $this->paymentMethod(['code' => 'cash']),
            'cod'      => $this->paymentMethod(['code' => 'cash_on_delivery']),
        ];
        $expected = ['store' => ['transfer', 'cash'], 'cod' => ['transfer', 'cod'], 'plain' => ['transfer']];

        foreach ($shippings as $name => $shipping) {
            $offered = array_column($this->quote($line, ['shipping_method_id' => $shipping->id])->assertOk()->json('data.payment_methods'), 'id');
            $this->assertSame(array_map(fn (string $key) => $payments[$key]->id, $expected[$name]), $offered, $name);
            foreach ($payments as $key => $payment) {
                $answer = $this->placeOrder($line, ['shipping_method_id' => $shipping->id, 'payment_method_id' => $payment->id]);
                in_array($key, $expected[$name], true) ? $answer->assertCreated() : $answer->assertStatus(422)->assertJsonValidationErrors(['payment_method_id']);
            }
        }

        $chosen = ['shipping_method_id' => $shippings['plain']->id, 'payment_method_id' => $payments['transfer']->id];
        $payments['transfer']->update(['is_active' => false]);
        $this->placeOrder($line, $chosen)->assertStatus(422)->assertJsonValidationErrors(['payment_method_id']);
        $payments['transfer']->update(['is_active' => true]);
        $payments['transfer']->delete();
        $this->placeOrder($line, $chosen)->assertStatus(422)->assertJsonValidationErrors(['payment_method_id']);
        $payments['transfer']->restore();
        $shippings['plain']->update(['is_active' => false]);
        $this->placeOrder($line, $chosen)->assertStatus(422)->assertJsonValidationErrors(['shipping_method_id']);
        $this->assertNotContains($shippings['plain']->id, array_column($this->quote($line, $chosen)->json('data.shipping_methods'), 'id'));
    }

    /**
     * @description Free shipping from an amount (N-07) counts the goods after the discount and says what is
     *   missing.
     * @input Shipping 5 EUR, free from 200; 1 and 2 pcs of 121 EUR; 2 pcs with a coupon of 50 EUR.
     * @output 5 with 79 missing; 0; 5 with 8 missing; the order has the same shipping.
     */
    public function test_free_shipping(): void
    {
        $this->fakeCaptcha();
        $product = $this->product();
        $shipping = $this->shippingMethod(['free_shipping_threshold' => 200]);
        $payment = $this->paymentMethod();
        $this->coupon(['code' => 'FIX50', 'discount_type' => 'fixed', 'discount_value' => 50]);
        $items = fn (int $quantity) => [['product_id' => $product->id, 'quantity' => $quantity]];
        $method = fn (int $quantity, array $body = []) => $this->quote($items($quantity), $body)->assertOk()->json('data.shipping_methods.0');

        $this->assertEquals(['id' => $shipping->id, 'price' => 5, 'missing_to_free' => 79], $method(1));
        $this->assertEquals(['id' => $shipping->id, 'price' => 0, 'missing_to_free' => null], $method(2));
        $this->assertEquals(['id' => $shipping->id, 'price' => 5, 'missing_to_free' => 8], $method(2, ['coupon_code' => 'FIX50']));
        $this->placeOrder($items(2), ['shipping_method_id' => $shipping->id, 'payment_method_id' => $payment->id])->assertCreated()
            ->assertJsonPath('data.shipping_amount', 0)->assertJsonPath('data.final_amount', 242);
    }

    /**
     * @description The fee of cash on delivery (N-08) is its own fee plus the fee of the carrier, a part of
     *   the total and of the VAT; a fee stored with a card is never charged (P-09) and cannot be saved.
     * @input COD fee 1 + carrier 2, shipping 5, goods 121; a card with an old fee 3; PUT of the fee of a card / of COD.
     * @output order fee 3, final 129, VAT of 129; card fee 0; 422 price / 200.
     */
    public function test_payment_fee(): void
    {
        $this->fakeCaptcha();
        $line = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $shipping = $this->shippingMethod(['allows_cod' => true, 'cod_price' => 2]);
        $cod = $this->paymentMethod(['code' => 'cash_on_delivery', 'price' => 1]);
        $card = $this->paymentMethod(['code' => 'stripe_card', 'price' => 3]);

        $this->assertEquals([3, 0], array_column($this->quote($line)->json('data.payment_methods'), 'fee'));
        $this->placeOrder($line, ['shipping_method_id' => $shipping->id, 'payment_method_id' => $cod->id])->assertCreated()
            ->assertJsonPath('data.payment_fee', 3)->assertJsonPath('data.final_amount', 129)->assertJsonPath('data.tax_amount', 22.39)
            ->assertJsonPath('data.vat.0.vat', 22.39);

        $this->signIn($this->userWith(['shop-payment-methods-update']));
        $save = fn (int $id) => $this->putJson("/api/shop/payment_methods/{$id}", ['name' => 'X', 'price' => 2, 'variable_symbol_type' => 'none']);
        $save($card->id)->assertStatus(422)->assertJsonValidationErrors(['price']);
        $save($cod->id)->assertOk();
    }

    /**
     * @description A carrier with pickup points needs the chosen one (N-09); it is stored with the order
     *   and only for such a carrier.
     * @input The order without / with the point; a carrier without points and a sent point.
     * @output 422 pickup_point; 201 with the point; 201 without it.
     */
    public function test_pickup_point(): void
    {
        $this->fakeCaptcha();
        $line = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $points = $this->shippingMethod(['code' => 'packeta', 'shipping_type' => 'pickup_point', 'requires_pickup_point' => true]);
        $courier = $this->shippingMethod();
        $payment = $this->paymentMethod();
        $body = ['shipping_method_id' => $points->id, 'payment_method_id' => $payment->id];

        $this->placeOrder($line, $body + ['pickup_point' => '  '])->assertStatus(422)->assertJsonValidationErrors(['pickup_point']);
        $this->placeOrder($line, $body + ['pickup_point' => ' Z-BOX Praha 1 '])->assertCreated()->assertJsonPath('data.pickup_point', 'Z-BOX Praha 1');
        $this->placeOrder($line, ['shipping_method_id' => $courier->id, 'pickup_point' => 'x'] + $body)->assertCreated()->assertJsonPath('data.pickup_point', null);
    }

    /**
     * @description A coupon for chosen products or categories (D-03) lowers only their lines, a category
     *   includes its subcategories; the order keeps the scope - goods added later are not discounted.
     * @input A in Clothes > T-shirts, B elsewhere (121 EUR each); 10 % for the product B; 10 % for Clothes; 10 % for an
     *   empty category; the order edited by the administration: + 1 pc of B.
     * @output discount 12.10 on B / on A; other_goods and 422; the edited order still 12.10, lines 12.10 / 0.
     */
    public function test_coupon_for_chosen_goods(): void
    {
        $this->fakeCaptcha();
        $clothes = $this->category(['name' => 'Clothes']);
        $shirts = $this->category(['name' => 'T-shirts', 'parent_id' => $clothes->id]);
        $a = $this->product(['category_id' => $shirts->id]);
        $b = $this->product();
        $this->coupon(['code' => 'ONLYB', 'applies_to' => 'products', 'target_ids' => [$b->id]]);
        $this->coupon(['code' => 'CLOTHES', 'applies_to' => 'categories', 'target_ids' => [$clothes->id]]);
        $this->coupon(['code' => 'EMPTY', 'applies_to' => 'categories', 'target_ids' => [$this->category()->id]]);
        $items = [['product_id' => $a->id, 'quantity' => 1], ['product_id' => $b->id, 'quantity' => 1]];
        $methods = ['shipping_method_id' => $this->shippingMethod()->id, 'payment_method_id' => $this->paymentMethod()->id];

        $this->quote($items, ['coupon_code' => 'ONLYB'])->assertJsonPath('data.totals.discount_amount', 12.1);
        $this->quote($items, ['coupon_code' => 'EMPTY'])->assertJsonPath('data.coupon.problem', 'other_goods')->assertJsonPath('data.totals.discount_amount', 0);
        $this->placeOrder($items, $methods + ['coupon_code' => 'EMPTY'])->assertStatus(422);

        $id = $this->placeOrder($items, $methods + ['coupon_code' => 'CLOTHES'])->assertCreated()->assertJsonPath('data.discount_amount', 12.1)->json('data.id');
        $order = ShopOrder::find($id);
        $this->assertSame(['applies_to' => 'categories', 'ids' => [$clothes->id]], $order->discount_scope);
        $this->assertSame(['12.10', '0.00'], $order->items->pluck('discount_amount')->all());

        $this->signIn($this->userWith(['shop-orders-update']));
        $lines = $order->items->map(fn ($item) => ['id' => $item->id, 'product_id' => $item->product_id, 'quantity' => 1, 'unit_price' => 121])->all();
        $lines[1]['quantity'] = 2;
        $this->putJson("/api/shop/orders/{$id}", ['items' => $lines])->assertOk()->assertJsonPath('data.discount_amount', 12.1)->assertJsonPath('data.final_amount', 355.9);
    }

    /**
     * @description The reason why a coupon does not apply is said (N-18); guessing codes is limited.
     * @input Codes below the minimum 200, expired, unknown; then COUPON_GUESSES unknown codes and a good one.
     * @output min_amount with 200, expired, invalid; too_many also for the good code; another minute: null.
     */
    public function test_reasons_of_a_coupon(): void
    {
        $line = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $this->coupon(['code' => 'MIN', 'min_order_amount' => 200]);
        $this->coupon(['code' => 'OLD', 'valid_until' => now()->subDays(2)]);
        $this->coupon(['code' => 'GOOD']);
        $problem = fn (string $code) => $this->quote($line, ['coupon_code' => $code])->assertOk()->json('data.coupon.problem');

        $this->quote($line, ['coupon_code' => 'MIN'])->assertJsonPath('data.coupon', ['code' => 'MIN', 'problem' => 'min_amount', 'min_order_amount' => 200]);
        $this->assertSame(['expired', 'invalid', null], [$problem('OLD'), $problem('NOPE'), $problem('GOOD')]);
        foreach (range(2, ShopCheckoutController::COUPON_GUESSES) as $i) {
            $problem("X{$i}");
        }
        $this->assertSame('too_many', $problem('GOOD'));
        $this->travel(61)->seconds();
        $this->assertNull($problem('GOOD'));
    }

    /**
     * @description Editing an order keeps the agreed shipping and fee; another method brings its own ones.
     * @input An order with COD (fee 2, shipping 5); the prices rise; a note is saved; then the payment changes to a
     *   transfer, then the shipping to the store.
     * @output unchanged; fee 0 and shipping 5; shipping 0.
     */
    public function test_edited_order_keeps_the_agreed_fees(): void
    {
        $this->fakeCaptcha();
        $line = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $shipping = $this->shippingMethod(['allows_cod' => true, 'cod_price' => 2]);
        $cod = $this->paymentMethod(['code' => 'cash_on_delivery']);
        $transfer = $this->paymentMethod();
        $store = $this->shippingMethod(['code' => 'store', 'shipping_type' => 'store', 'base_price' => 0]);
        $id = $this->placeOrder($line, ['shipping_method_id' => $shipping->id, 'payment_method_id' => $cod->id])->assertCreated()->json('data.id');
        $shipping->update(['cod_price' => 9, 'base_price' => 9]);

        $this->signIn($this->userWith(['shop-orders-update']));
        $edit = fn (array $body) => $this->putJson("/api/shop/orders/{$id}", $body)->assertOk()->json('data');
        $amounts = fn (array $order) => [$order['shipping_amount'], $order['payment_fee'], $order['final_amount']];
        $this->assertEquals([5, 2, 128], $amounts($edit(['notes' => 'x', 'payment_method_id' => $cod->id])));
        $this->assertEquals([5, 0, 126], $amounts($edit(['payment_method_id' => $transfer->id])));
        $this->assertEquals([0, 0, 121], $amounts($edit(['shipping_method_id' => $store->id])));
    }
}
