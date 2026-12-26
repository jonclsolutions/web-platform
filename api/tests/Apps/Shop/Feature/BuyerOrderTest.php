<?php

/**
 * @file BuyerOrderTest.php
 * @path api/tests/Apps/Shop/Feature/BuyerOrderTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of what the buyer does on the page of the order: canceling it and choosing another payment.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures; a stand-in of the gateway (Http::fake), nothing leaves the test.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopNewOrder;
use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Services\UnpaidOrders;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description POST /api/shop/public/orders/{number}/cancel and /payment-method.
 */
class BuyerOrderTest extends TestCase
{
    use ShopFixtures;

    /** @var int Status the stand-in of the gateway answers a refund with. */
    private int $gateway = 200;

    /** @description The key of the links, the shop and the stand-in of the gateway, which returns the money and closes the pages. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        ShopSiteSetting::create(['is_shop_active' => true]);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.stripe.com/v1/refunds*' => fn ($request) => $this->gateway === 200
                ? Http::response(['id' => 're_1', 'status' => 'succeeded', 'amount' => (int) $request->data()['amount']])
                : Http::response(['error' => ['code' => 'x']], $this->gateway),
            'https://api.stripe.com/v1/checkout/sessions*' => fn ($request) => Http::response(['id' => 'cs_1', 'status' => 'expired', 'payment_status' => 'unpaid']),
        ]);
    }

    /**
     * @description Does something with an order on its page.
     * @param ShopOrder $order The order.
     * @param string $what '' = shows it, cancel, payment-method.
     * @param array<string, mixed> $body More of the body.
     * @return \Illuminate\Testing\TestResponse
     */
    private function buyer(ShopOrder $order, string $what, array $body = [])
    {
        $this->travel(61)->seconds();

        return $this->postJson("/api/shop/public/orders/{$order->order_number}" . ($what ? "/{$what}" : ''), $body + ['key' => $order->accessKey()]);
    }

    /**
     * @description A canceled order gives back the goods and the coupon and tells the buyer, and the shop when it wants to know.
     * @input Accepted unpaid order of 2 pieces with a coupon, canceled; canceled again; a wrong key.
     * @output 200 canceled by the buyer, pieces and the use of the coupon back; e-mails; log without personal data; 409; 404.
     */
    public function test_cancels_an_order(): void
    {
        ShopSiteSetting::first()->update(['new_order_email' => 'orders@example.com']);
        $mug = $this->product(['stock_quantity' => 5]);
        $coupon = $this->coupon(['usage_count' => 1]);
        $order = $this->order(null, ['customer_email' => 'eva@example.com', 'status' => 'confirmed', 'coupon_id' => $coupon->id], [[$mug, 2]]);
        $this->buyer($order, '')->assertJsonPath('data.can_cancel', true);
        $this->buyer($order, 'cancel')->assertOk()->assertJsonPath('data.status', 'canceled')->assertJsonPath('data.payment_status', 'unpaid')->assertJsonPath('data.can_cancel', false);
        $this->assertNotNull($order->fresh()->canceled_by_buyer_at);
        $this->assertSame([7, 0], [$mug->fresh()->stock_quantity, (int) $coupon->fresh()->usage_count]);
        Mail::assertQueued(ShopOrderProgress::class, fn (ShopOrderProgress $mail) => $mail->kind === 'cancellation' && $mail->hasTo('eva@example.com'));
        Mail::assertQueued(ShopNewOrder::class, fn (ShopNewOrder $mail) => $mail->canceled && $mail->hasTo('orders@example.com') && str_contains($mail->render(), 'Zákazník zrušil objednávku') && !str_contains($mail->render(), 'Vraťte peníze'));
        $this->assertShopLog('update', 'canceled by the buyer');
        $this->assertStringNotContainsString('eva@example.com', json_encode(\App\Apps\Shop\Models\ShopLog::all()));
        $this->buyer($order, 'cancel')->assertStatus(409);
        $this->buyer($order, 'cancel', ['key' => 'x'])->assertNotFound();
        $this->assertSame(7, $mug->fresh()->stock_quantity);
    }

    /**
     * @description Once the shop prepares the goods, only the shop cancels.
     * @input Orders being prepared, sent, with a parcel, with a withdrawal, with a payment the bank is working on.
     * @output can_cancel false and 409 every time, nothing changed.
     */
    public function test_when_it_cannot_be_canceled(): void
    {
        [$parcel, $withdrawn, $bank] = [$this->order(), $this->order(), $this->order()];
        ShopShipment::create(['order_id' => $parcel->id]);
        ShopWithdrawal::create(['order_id' => $withdrawn->id, 'order_number' => $withdrawn->order_number, 'name' => 'Eva', 'email' => 'eva@example.com']);
        ShopPayment::create(['order_id' => $bank->id, 'amount' => 1, 'currency' => 'EUR', 'status' => ShopPayment::PROCESSING, 'gateway_transaction_id' => 'cs_9']);
        foreach ([$this->order(null, ['status' => 'processing']), $this->order(null, ['status' => 'shipped']), $parcel, $withdrawn, $bank] as $order) {
            $this->buyer($order, '')->assertJsonPath('data.can_cancel', false);
            $this->buyer($order, 'cancel')->assertStatus(409);
            $this->assertNotSame('canceled', $order->fresh()->status);
        }
    }

    /**
     * @description Money paid online goes back at once; money of a transfer, or refused by the gateway, waits for the shop.
     * @input Order paid by card; the same with a gateway that refuses; order paid by a transfer. Then the list of the orders to settle.
     * @output refunded; canceled and paid ×2, both among the orders to settle, the first one not.
     */
    public function test_returns_the_money(): void
    {
        $card = $this->paymentMethod(['code' => 'stripe_card', 'name' => 'Card'])->id;
        $paid = function (string $session) use ($card): ShopOrder {
            $order = $this->order(null, ['status' => 'confirmed', 'payment_status' => 'paid', 'final_amount' => 100, 'payment_method_id' => $card], [[$this->product(), 1]]);
            ShopPayment::create(['order_id' => $order->id, 'gateway_transaction_id' => $session, 'intent_id' => "pi_{$session}", 'amount' => 100, 'currency' => 'EUR', 'status' => 'paid', 'paid_at' => now()]);

            return $order;
        };
        [$first, $second] = [$paid('cs_1'), $paid('cs_2')];
        $transfer = $this->order(null, ['status' => 'confirmed', 'payment_status' => 'paid', 'final_amount' => 100]);
        $this->buyer($first, 'cancel')->assertOk()->assertJsonPath('data.payment_status', 'refunded');
        $this->assertShopLog('payment_refund', '100');
        $this->gateway = 400;
        $this->buyer($second, 'cancel')->assertOk()->assertJsonPath('data.status', 'canceled')->assertJsonPath('data.payment_status', 'paid');
        $this->buyer($transfer, 'cancel')->assertOk()->assertJsonPath('data.payment_status', 'paid');
        $this->signIn($this->userWith(['shop-orders-view']));
        $this->assertEqualsCanonicalizing([$second->id, $transfer->id], array_column($this->getJson('/api/shop/orders?preset=to_settle')->json('data'), 'id'));
    }

    /**
     * @description An unpaid order can get another payment: the offered ones for the shipping and the currency, with their fee.
     * @input Card order of 121 + 5 shipping with an open page; choices; changed to cash on delivery (fee 2), then to a transfer; a payment that is off; an unknown one.
     * @output The transfer with 126 and the cash with 128; the page closed, 128; 126 with the payment details; 409 ×2.
     */
    public function test_another_payment(): void
    {
        $card = $this->paymentMethod(['code' => 'stripe_card', 'name' => 'Card']);
        $transfer = $this->paymentMethod(['code' => 'bank_transfer_cz', 'name' => 'Transfer', 'bank_account_number' => '123', 'bank_account_code' => '0100']);
        $cash = $this->paymentMethod(['code' => 'cash_on_delivery', 'name' => 'Cash', 'price' => 2]);
        $off = $this->paymentMethod(['code' => 'cash', 'name' => 'Off', 'is_active' => false]);
        $order = $this->order(null, ['payment_method_id' => $card->id, 'shipping_method_id' => $this->shippingMethod(['allows_cod' => true])->id, 'payment_status' => 'failed', 'shipping_amount' => 5], [[$this->product(), 1]]);
        $payment = ShopPayment::create(['order_id' => $order->id, 'gateway_transaction_id' => 'cs_1', 'amount' => 126, 'currency' => 'EUR', 'status' => 'open']);

        $choices = collect($this->buyer($order, '')->assertOk()->json('data.payment_choices'))->pluck('total', 'id')->all();
        $this->assertEquals([$transfer->id => 126, $cash->id => 128], $choices);
        $this->buyer($order, 'payment-method', ['payment_method_id' => $cash->id])->assertOk()->assertJsonPath('data.payment_method', 'Cash')->assertJsonPath('data.final_amount', 128)
            ->assertJsonPath('data.payment_fee', 2)->assertJsonPath('data.payment_status', 'pending');
        $this->assertSame('expired', $payment->fresh()->status);
        $this->buyer($order, 'payment-method', ['payment_method_id' => $transfer->id])->assertOk()->assertJsonPath('data.final_amount', 126)->assertJsonPath('data.payment_details.account', '123/0100');
        foreach ([$off->id, 999] as $id) {
            $this->buyer($order, 'payment-method', ['payment_method_id' => $id])->assertStatus(409);
        }
        $this->buyer($order, 'payment-method')->assertStatus(422);
        $this->assertShopLog('update', 'another payment (bank_transfer_cz)');
    }

    /**
     * @description A paid, accepted or old order keeps its payment; the time to pay online runs from the change.
     * @input Paid, accepted and 8 days old order; an order of 3 days changed to the card, the run of the unpaid orders after 1 and 25 hours.
     * @output No choices ×3; the order waits, then it is canceled.
     */
    public function test_time_of_another_payment(): void
    {
        $card = $this->paymentMethod(['code' => 'stripe_card', 'name' => 'Card']);
        foreach ([['payment_status' => 'paid'], ['status' => 'confirmed'], ['created_at' => now()->subDays(8)]] as $state) {
            $order = $this->order(null, ['final_amount' => 100]);
            $order->forceFill($state)->save();
            $this->buyer($order, '')->assertJsonPath('data.payment_choices', []);
        }
        $order = $this->order(null, ['final_amount' => 100, 'payment_method_id' => $this->paymentMethod(['code' => 'bank_transfer_sepa', 'bank_iban' => 'CZ1'])->id, 'shipping_method_id' => $this->shippingMethod()->id], [[$this->product(), 1]]);
        $order->forceFill(['created_at' => now()->subDays(3)])->save();
        $this->buyer($order, 'payment-method', ['payment_method_id' => $card->id])->assertOk()->assertJsonPath('data.can_pay_online', true);
        foreach ([1 => 'pending', 25 => 'canceled'] as $hours => $status) {
            $this->travel($hours)->hours();
            app(UnpaidOrders::class)->run();
            $this->assertSame($status, $order->fresh()->status);
        }
    }
}
