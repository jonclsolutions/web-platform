<?php

/**
 * @file CheckoutPrivacyTest.php
 * @path tests/Apps/Shop/Feature/CheckoutPrivacyTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature test of the checkout: the answer never contains the stored record of the customer the order was linked to.
 * @dependencies ShopSchema, ShopFixtures, CommonFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopOrder;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description POST /api/shop/checkout/create-order.
 */
class CheckoutPrivacyTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description Somebody orders with the e-mail of an existing customer: the order is linked to him, but the answer shows only what the
     *   buyer typed. The administration still sees the customer.
     * @input Customer eva@example.com with a name, address, phone and an internal note; an order of "Jan Novak" with her e-mail.
     * @output 201 without any of her data; the order linked to her; the detail for the administrator with her name.
     */
    public function test_answer_hides_the_stored_customer(): void
    {
        Mail::fake();
        $this->fakeCaptcha();
        $stored = ['first_name' => 'Evelina', 'last_name' => 'Secretova', 'phone' => '+420777999888', 'address' => 'Hidden 7', 'city' => 'Brno', 'notes' => 'Internal remark'];
        $customer = $this->customer(['email' => 'eva@example.com'] + $stored);
        $product = $this->product();
        $shipping = $this->shippingMethod();

        $response = $this->postJson('/api/shop/checkout/create-order', [
            'email' => 'eva@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222', 'address' => 'Main 1', 'city' => 'Praha', 'postal_code' => '11000', 'country' => 'CZ',
            'payment_method_id' => $this->paymentMethod()->id, 'shipping_method_id' => $shipping->id, 'items' => [['product_id' => $product->id, 'quantity' => 1]], 'terms_accepted' => true,
            'total_amount' => 121 + (float) $shipping->base_price,
        ] + $this->captcha())->assertCreated();
        foreach ($stored as $value) {
            $this->assertStringNotContainsString(trim(json_encode($value), '"'), $response->getContent(), $value);
        }

        $order = ShopOrder::sole();
        $this->assertSame($customer->id, $order->customer_id);
        $this->signIn($this->userWith(['shop-orders-view']));
        $this->getJson("/api/shop/orders/{$order->id}")->assertOk()->assertJsonPath('data.customer.first_name', 'Evelina');
    }
}
