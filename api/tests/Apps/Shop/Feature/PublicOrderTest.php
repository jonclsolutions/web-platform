<?php

/**
 * @file PublicOrderTest.php
 * @path api/tests/Apps/Shop/Feature/PublicOrderTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the page of an order for its buyer: what it shows, who gets it, the links in the e-mails.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Http\Controllers\ShopPublicOrderController;
use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Mail\ShopPaymentReminder;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description POST /api/shop/public/orders/{number}.
 */
class PublicOrderTest extends TestCase
{
    use ShopFixtures;

    /** @description Key of the application - the secret of the links is made of it. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
    }

    /**
     * @description Asks for the page of an order.
     * @param ShopOrder $order The order.
     * @param mixed $key Key, null = the right one.
     * @return \Illuminate\Testing\TestResponse
     */
    private function page(ShopOrder $order, mixed $key = null)
    {
        return $this->postJson("/api/shop/public/orders/{$order->order_number}", ['key' => $key ?? $order->accessKey()]);
    }

    /**
     * @description The buyer sees the goods, amounts, where to pay and the tracking, never the internal note; the payment details only
     *   while the money is waited for. It works in maintenance as well.
     * @input Order by a bank transfer with an internal note and a message; the shop in maintenance; then paid and sent.
     * @output details with the variable symbol and the day to pay by, no notes / cost / ids; no-store; then null details and the tracking link.
     */
    public function test_shows_the_order_to_its_buyer(): void
    {
        ShopSiteSetting::create(['is_shop_active' => false]);
        $order = $this->order(null, ['customer_first_name' => 'Eva', 'customer_last_name' => 'Nova', 'customer_email' => 'eva@example.com', 'notes' => 'INTERNAL', 'customer_note' => 'Ring twice',
            'payment_method_id' => $this->paymentMethod(['code' => 'bank_transfer_cz', 'bank_account_number' => '123', 'bank_account_code' => '0100', 'variable_symbol_type' => 'order_number'])->id,
            'shipping_method_id' => $this->shippingMethod(['tracking_url' => 'https://c.example/{T}'])->id], [[$this->product(['name' => 'Mug']), 2]]);
        $response = $this->page($order)->assertOk()->assertJsonPath('data.items.0.name', 'Mug')->assertJsonPath('data.items.0.total_price', 242)
            ->assertJsonPath('data.payment_details', ['account' => '123/0100', 'variable_symbol' => $order->order_number])->assertJsonPath('data.customer_note', 'Ring twice')->assertJsonPath('data.name', 'Eva Nova');
        $this->assertNotNull($response->json('data.pay_by'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        foreach (['INTERNAL', 'cost', 'eva@example.com', '"id"', 'steps'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }

        $order->update(['payment_status' => 'paid', 'status' => 'shipped', 'tracking_number' => 'P1']);
        $this->page($order)->assertOk()->assertJsonPath('data.payment_details', null)->assertJsonPath('data.pay_by', null)->assertJsonPath('data.tracking_url', 'https://c.example/P1');
    }

    /**
     * @description Every refusal looks the same: wrong, missing or foreign key, unknown number, order in the trash, too old, erased customer.
     * @input The requests above; 31 requests in a minute.
     * @output 404 with the same body; 429.
     */
    public function test_refusals(): void
    {
        $order = $this->order(null, ['status' => 'shipped'], [[$this->product(), 1]]);
        $other = $this->order();
        $refused = fn ($response) => $response->assertNotFound()->assertExactJson(['message' => 'Order not found.']);
        $refused($this->page($order, 'x'));
        $refused($this->page($order, ['a']));
        $refused($this->page($order, $other->accessKey()));
        $refused($this->postJson('/api/shop/public/orders/2020010001', ['key' => str_repeat('0', ShopOrder::ACCESS_KEY_LENGTH)]));
        $other->delete();
        $refused($this->page($other));

        $this->travelTo(now()->addMonths(ShopPublicOrderController::VALID_MONTHS)->addDay());
        $refused($this->page($order));
        $this->travelBack();
        $this->page($order)->assertOk();
        $order->customer->anonymize();
        $this->page($order)->assertOk(); // the parcel is still on its way
        $order->update(['status' => 'delivered']);
        $refused($this->page($order));

        foreach (range(1, 30) as $i) {
            $last = $this->page($order);
        }
        $last->assertStatus(429);
    }

    /**
     * @description Every e-mail of an order leads to its page in the language of the order; the key is behind #.
     * @input Confirmation, reminder and progress of an English order.
     * @output /en/shop/order/<number>#<key> in all of them.
     */
    public function test_links_in_the_emails(): void
    {
        config(['app.frontend_url' => 'https://shop.example']);
        $order = $this->order(null, ['lang' => 'en', 'payment_method_id' => $this->paymentMethod()->id, 'shipping_method_id' => $this->shippingMethod()->id], [[$this->product(), 1]]);
        $url = "https://shop.example/en/shop/order/{$order->order_number}#{$order->accessKey()}";
        $this->assertSame($url, $order->publicUrl());
        foreach ([new ShopOrderConfirmation($order), new ShopPaymentReminder($order), new ShopOrderProgress($order, 'shipped')] as $mail) {
            $this->assertStringContainsString('href="' . $url . '"', $mail->render());
        }
    }
}
