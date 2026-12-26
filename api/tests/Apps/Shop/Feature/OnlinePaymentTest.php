<?php

/**
 * @file OnlinePaymentTest.php
 * @path api/tests/Apps/Shop/Feature/OnlinePaymentTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the online payments: opening the payment page, the way back, the messages of the gateway, payments that
 *   cannot be settled, canceled orders and lost messages.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures; a stand-in of the gateway (Http::fake), nothing leaves the test.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderCanceled;
use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Services\UnpaidOrders;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description POST shop/public/orders/{number}/pay, shop/webhooks/stripe; OnlinePayments.
 */
class OnlinePaymentTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var array<string, array<string, mixed>> Sessions of the stand-in of the gateway. */
    private array $sessions = [];

    /** @var int Status the stand-in answers with (200 = it works). */
    private int $gateway = 200;

    /** @description The shop, its key and the stand-in of the gateway. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'app.frontend_url' => 'https://shop.example']);
        ShopSiteSetting::create(['is_shop_active' => true]);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/checkout/sessions*' => function (Sent $request) {
            if ($this->gateway !== 200) {
                return Http::response(['error' => ['type' => 'api_error', 'message' => 'secret detail']], $this->gateway);
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/sessions')) {
                $id = 'cs_test_' . (count($this->sessions) + 1);
                $data = $request->data();
                $this->sessions[$id] = ['id' => $id, 'status' => 'open', 'payment_status' => 'unpaid', 'livemode' => false, 'url' => "https://checkout.stripe.com/c/pay/{$id}", 'payment_intent' => null,
                    'amount_total' => (int) $data['line_items'][0]['price_data']['unit_amount'], 'currency' => $data['line_items'][0]['price_data']['currency']];

                return Http::response($this->sessions[$id]);
            }
            preg_match('~sessions/([^/]+)(/expire)?$~', $path, $m);
            if (isset($m[2])) {
                if ($this->sessions[$m[1]]['status'] !== 'open') {
                    return Http::response(['error' => ['type' => 'invalid_request_error']], 400);
                }
                $this->sessions[$m[1]]['status'] = 'expired';
            }

            return Http::response($this->sessions[$m[1]]);
        }]);
    }

    /**
     * @description An order paid by card.
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopOrder
     */
    private function cardOrder(array $attributes = []): ShopOrder
    {
        $method = \App\Apps\Shop\Models\ShopPaymentMethod::where('code', 'stripe_card')->first() ?? $this->paymentMethod(['code' => 'stripe_card', 'name' => 'Card']);

        return $this->order(null, $attributes + ['customer_email' => 'eva@example.com', 'customer_first_name' => 'Eva', 'final_amount' => 121.5, 'currency' => 'CZK', 'payment_method_id' => $method->id], [[$this->product(), 1]]);
    }

    /**
     * @description Asks for the payment page of an order.
     * @param ShopOrder $order The order.
     * @return \Illuminate\Testing\TestResponse
     */
    private function pay(ShopOrder $order)
    {
        return $this->postJson("/api/shop/public/orders/{$order->order_number}/pay", ['key' => $order->accessKey()]);
    }

    /**
     * @description The buyer pays on the page of the gateway.
     * @param string $id Session.
     * @param array<string, mixed> $more Overrides.
     * @return void
     */
    private function paidAt(string $id, array $more = []): void
    {
        $this->sessions[$id] = $more + ['status' => 'complete', 'payment_status' => 'paid', 'url' => null, 'payment_intent' => ['id' => "pi_{$id}", 'status' => 'succeeded']] + $this->sessions[$id];
    }

    /**
     * @description A message of the gateway.
     * @param string $id Session.
     * @param string $type Type of the event.
     * @param string|null $signature Header, null = the right one.
     * @return \Illuminate\Testing\TestResponse
     */
    private function message(string $id, string $type = 'checkout.session.completed', ?string $signature = null)
    {
        $body = json_encode(['id' => 'evt_1', 'type' => $type, 'data' => ['object' => ['id' => $id, 'customer_details' => ['email' => 'private@example.com']]]]);
        $time = now()->getTimestamp();

        return $this->call('POST', '/api/shop/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature ?? "t={$time},v1=" . str_repeat('0', 64) . ',v1=' . hash_hmac('sha256', "{$time}.{$body}", 'whsec_shop') . ',v0=x'], $body);
    }

    /**
     * @description The price of an order paid by card went up: the page takes exactly the difference, a sent step does not close it and the money is
     *   counted; the same page paid after the shop settled the difference another way is a payment too many.
     * @input  Paid 121.50, new price 171.50; pay, shipped, paid at the gateway; another order settled by hand before its page is paid.
     * @output 5000 minor units; paid_amount 171.5, amount_due 0, still paid, no problem, no page any more; problem duplicate.
     */
    public function test_a_difference_is_paid_online(): void
    {
        $raised = function (): ShopOrder {
            $order = $this->cardOrder(['payment_status' => 'paid', 'status' => 'confirmed']);
            $order->update(['final_amount' => 171.5]);

            return $order;
        };
        $order = $raised();
        $this->postJson("/api/shop/public/orders/{$order->order_number}", ['key' => $order->accessKey()])->assertOk()->assertJsonPath('data.can_pay_online', true)
            ->assertJsonPath('data.amount_to_pay', 50)->assertJsonPath('data.pay_online_by', null);
        $this->pay($order)->assertOk();
        $this->assertSame(5000, $this->sessions['cs_test_1']['amount_total']);
        $order->fresh()->update(['status' => 'shipped']);
        $this->assertSame('open', $this->sessions['cs_test_1']['status']);
        $this->paidAt('cs_test_1');
        $this->message('cs_test_1')->assertOk();
        $order->refresh();
        $this->assertSame(['paid', 171.5, 0.0, null], [$order->payment_status, (float) $order->paid_amount, (float) $order->amount_due, ShopPayment::sole()->problem]);
        $this->pay($order)->assertStatus(409);

        $other = $raised();
        $this->pay($other)->assertOk();
        $this->paidAt('cs_test_2');
        ShopOrder::withoutEvents(fn () => $other->fresh()->update(['amount_due' => 0, 'paid_amount' => 171.5]));
        $this->message('cs_test_2')->assertOk();
        $this->assertSame(ShopPayment::PROBLEM_DUPLICATE, ShopPayment::latest('id')->first()->problem);
    }

    /**
     * @description The payment page is opened for exactly the amount of the order, without what was ordered; asked again it is the same page.
     * @input An order for 121.50 CZK; pay twice; with a wrong key.
     * @output 200 with the address; one session: 12150 czk, card, Czech, address back with a token that is not stored; 404.
     */
    public function test_opens_one_payment_page(): void
    {
        $order = $this->cardOrder(['lang' => 'cz']);
        $this->postJson("/api/shop/public/orders/{$order->order_number}", ['key' => $order->accessKey()])->assertOk()->assertJsonPath('data.can_pay_online', true)->assertJsonPath('data.payment_processing', false);
        $this->pay($order)->assertOk()->assertExactJson(['data' => ['url' => 'https://checkout.stripe.com/c/pay/cs_test_1']]);
        $this->pay($order)->assertOk()->assertJsonPath('data.url', 'https://checkout.stripe.com/c/pay/cs_test_1');
        $this->assertCount(1, $this->sessions);

        /** @var Sent $sent */
        $sent = Http::recorded()->first()[0];
        $data = $sent->data();
        $this->assertSame(['12150', 'czk', 'Číslo objednávky ' . $order->order_number], [(string) $data['line_items'][0]['price_data']['unit_amount'], $data['line_items'][0]['price_data']['currency'], $data['line_items'][0]['price_data']['product_data']['name']]);
        $this->assertSame([['card'], 'cs', 'false', 'eva@example.com'], [$data['payment_method_types'], $data['locale'], $data['adaptive_pricing']['enabled'], $data['customer_email']]);
        $this->assertTrue($sent->hasHeader('Idempotency-Key') && $sent->hasHeader('Stripe-Version') && $sent->hasHeader('Authorization', 'Bearer sk_test_shop'));
        $this->assertGreaterThanOrEqual(now()->addMinutes(30)->getTimestamp(), (int) $data['expires_at']);
        $this->assertLessThanOrEqual(now()->addHours(24)->getTimestamp(), (int) $data['expires_at']);
        $this->assertStringNotContainsString('Produ', $sent->body());
        $this->assertStringContainsString("/shop/order/{$order->order_number}?payment=", $data['success_url']);
        $token = substr($data['success_url'], strpos($data['success_url'], '=') + 1);
        $this->assertStringNotContainsString($token, json_encode(DB::table('shop_payments')->get()));

        $payment = ShopPayment::sole();
        $this->assertSame(['open', '121.50', 'CZK', true, 'cs_test_1'], [$payment->status, $payment->amount, $payment->currency, $payment->is_test, $payment->gateway_transaction_id]);
        $this->postJson("/api/shop/public/orders/{$order->order_number}/pay", ['key' => 'x'])->assertNotFound();
    }

    /**
     * @description The buyer who comes back from the payment page sees the result at once, by the token of that payment only.
     * @input The way back before paying; after paying; a wrong token; the token with another order; a day later.
     * @output pending with the key of the page; paid and confirmed, an e-mail; 404 ×3.
     */
    public function test_the_way_back_settles_the_order(): void
    {
        $order = $this->cardOrder();
        $this->pay($order)->assertOk();
        $token = substr(Http::recorded()->first()[0]->data()['success_url'], -48);
        $back = fn (string $number, string $token) => $this->postJson("/api/shop/public/orders/{$number}", ['payment' => $token]);

        $back($order->order_number, $token)->assertOk()->assertJsonPath('data.payment_status', 'pending')->assertJsonPath('data.can_pay_online', true)->assertJsonPath('meta.order_key', $order->accessKey());
        $this->paidAt('cs_test_1');
        $back($order->order_number, $token)->assertOk()->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.can_pay_online', false);
        $this->assertNotNull($order->fresh()->paid_at);
        Mail::assertQueued(ShopOrderProgress::class, 1);

        $back($order->order_number, str_repeat('x', 48))->assertNotFound();
        $back($this->cardOrder()->order_number, $token)->assertNotFound();
        $this->travel(26)->hours();
        $back($order->order_number, $token)->assertNotFound();
    }

    /**
     * @description A message of the gateway settles the order once, however many times it comes.
     * @input The same message twice, then "expired" of the paid session; a session of another system; an event of another type.
     * @output 200 each time; paid once, one e-mail and one log row without the data of the buyer; the states of the payment in its log.
     */
    public function test_messages_settle_the_order(): void
    {
        $order = $this->cardOrder();
        $this->pay($order);
        $this->paidAt('cs_test_1');
        $this->message('cs_test_1')->assertOk();
        $this->message('cs_test_1')->assertOk();
        $this->message('cs_test_1', 'checkout.session.expired')->assertOk();
        $this->message('cs_other')->assertOk();
        $this->message('x', 'customer.created')->assertOk();

        $this->assertSame(['confirmed', 'paid'], [$order->fresh()->status, $order->fresh()->payment_status]);
        $payment = ShopPayment::sole();
        $this->assertSame(['paid', 'pi_cs_test_1', null], [$payment->status, $payment->intent_id, $payment->problem]);
        $this->assertSame([[null, 'open'], ['open', 'paid']], DB::table('shop_payment_logs')->orderBy('id')->get()->map(fn ($row) => [$row->old_status, $row->new_status])->all());
        Mail::assertQueued(ShopOrderProgress::class, 1);
        $this->assertShopLog('payment', "Order {$order->order_number} was paid online: 121.50 CZK (test mode).");
        $this->assertStringNotContainsString('private@example.com', json_encode(DB::table('shop_logs')->get()));
        $this->pay($order)->assertStatus(409);

        $this->signIn($this->userWith(['shop-orders-view']));
        $this->getJson("/api/shop/orders/{$order->id}")->assertOk()->assertJsonPath('data.payments.0.status', 'paid')->assertJsonPath('data.payments.0.gateway_url', 'https://dashboard.stripe.com/test/payments/pi_cs_test_1');
    }

    /**
     * @description SECURITY: a message without the right signature does nothing.
     * @input No signature; a wrong one; a right one that is six minutes old; the secret not set; a body changed after signing.
     * @output 400 ×3 without a request to the gateway, the time of the wrong one stored; 503; the order still waits.
     */
    public function test_forged_messages(): void
    {
        $order = $this->cardOrder();
        $this->pay($order);
        $this->paidAt('cs_test_1');
        $asked = Http::recorded()->count();

        $this->message('cs_test_1', signature: '')->assertStatus(400);
        $this->message('cs_test_1', signature: 't=' . now()->getTimestamp() . ',v1=' . str_repeat('a', 64))->assertStatus(400);
        $body = json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_test_1']]]);
        $old = now()->subMinutes(6)->getTimestamp();
        $send = fn (int $time, string $signed, string $sent) => $this->call('POST', '/api/shop/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$signed}", 'whsec_shop')], $sent);
        $send($old, $body, $body)->assertStatus(400);
        $send(now()->getTimestamp(), $body, $body . ' ')->assertStatus(400);
        $this->assertSame($asked, Http::recorded()->count());
        $this->assertNotNull($order->paymentMethod->fresh()->webhook_failed_at);
        $this->assertNull($order->paymentMethod->fresh()->webhook_ok_at);
        $this->assertSame('pending', $order->fresh()->payment_status);

        $order->paymentMethod->update(['config' => ['secret_key' => 'sk_test_shop']]);
        $this->message('cs_test_1')->assertStatus(503);
    }

    /**
     * @description Money that cannot be settled waits for the shop: the order was canceled, already paid or has another amount.
     * @input Payments finished after each of these changes (the page could not be closed - the gateway was down).
     * @output The order is untouched, the payment has its problem, no e-mail; three to settle in the notifications.
     */
    public function test_payments_with_a_problem(): void
    {
        $orders = ['canceled' => $this->cardOrder(), 'duplicate' => $this->cardOrder(), 'amount' => $this->cardOrder()];
        $change = ['canceled' => ['status' => 'canceled'], 'duplicate' => ['payment_status' => 'paid'], 'amount' => ['final_amount' => 200]];
        $n = 0;
        foreach ($orders as $problem => $order) {
            $this->pay($order)->assertOk();
            DB::table('shop_orders')->where('id', $order->id)->update($change[$problem]);
            $this->paidAt('cs_test_' . ++$n);
            $this->message("cs_test_{$n}")->assertOk();
            $this->assertSame([$problem, 'paid'], [$order->payments()->sole()->problem, $order->payments()->sole()->status]);
            $this->assertSame(['canceled' => 'pending', 'duplicate' => 'paid', 'amount' => 'pending'][$problem], $order->fresh()->payment_status);
            $this->assertShopLog('payment_problem', "Order {$order->order_number} was paid online (121.50 CZK (test mode)), but it cannot be settled: {$problem}.");
        }
        Mail::assertNothingQueued();
        $this->assertSame(3, ShopPayment::toSettle()->count());
        $orders['amount']->update(['payment_status' => 'paid']);
        $this->assertSame(2, ShopPayment::toSettle()->count());
    }

    /**
     * @description A page of an order that is not to be paid any more is closed; a new amount gets a new page.
     * @input The order canceled in the administration; another one with a changed amount, then paid again.
     * @output The sessions expired, the payments too; the second page for the new amount.
     */
    public function test_closes_pages_nobody_should_pay(): void
    {
        $canceled = $this->cardOrder();
        $this->pay($canceled);
        $canceled->update(['status' => 'canceled']);
        $this->assertSame(['expired', 'expired'], [$this->sessions['cs_test_1']['status'], $canceled->payments()->sole()->status]);
        $this->pay($canceled)->assertStatus(409);

        $changed = $this->cardOrder();
        $this->pay($changed);
        $changed->update(['final_amount' => 50]);
        $this->pay($changed)->assertOk()->assertJsonPath('data.url', 'https://checkout.stripe.com/c/pay/cs_test_3');
        $this->assertSame(['expired', 'open'], $changed->payments()->pluck('status')->all());
        $this->assertSame(5000, $this->sessions['cs_test_3']['amount_total']);
    }

    /**
     * @description The automatic cancellation of an unpaid order: a payment of the last moment wins, without an answer of the gateway the
     *   order waits, otherwise the page is closed and the order canceled.
     * @input Three orders a day old: paid without a message, the gateway down, nobody paid.
     * @output paid and confirmed; still pending; canceled with an expired payment.
     */
    public function test_automatic_cancellation(): void
    {
        $order = $this->cardOrder();
        $this->pay($order);
        $this->paidAt('cs_test_1');
        $this->travel(25)->hours();
        app(UnpaidOrders::class)->run();
        $this->assertSame(['confirmed', 'paid'], [$order->fresh()->status, $order->fresh()->payment_status]);

        $order = $this->cardOrder();
        $this->pay($order);
        $this->travel(25)->hours();
        $this->gateway = 503;
        app(UnpaidOrders::class)->run();
        $this->assertSame('pending', $order->fresh()->status);
        $this->gateway = 200;
        app(UnpaidOrders::class)->run();
        $this->assertSame(['canceled', 'expired'], [$order->fresh()->status, $order->payments()->sole()->status]);
        Mail::assertQueued(ShopOrderCanceled::class, 1);
    }

    /**
     * @description A lost message does not lose the payment: the scheduler asks by itself; a payment the bank works on is not paid again.
     * @input A paid session without a message, asked at once and after 11 minutes; a finished but unconfirmed one, then refused.
     * @output Nothing at once, then paid; processing: no second payment; failed: it can be paid again.
     */
    public function test_lost_messages_and_slow_banks(): void
    {
        $order = $this->cardOrder();
        $this->pay($order);
        $this->paidAt('cs_test_1');
        $this->artisan('shop:sync-payments')->expectsOutput('Found paid: 0.')->assertSuccessful();
        $this->travel(11)->minutes();
        $this->artisan('shop:sync-payments')->expectsOutput('Found paid: 1.')->assertSuccessful();
        $this->assertSame('paid', $order->fresh()->payment_status);

        $slow = $this->cardOrder();
        $this->pay($slow);
        $this->paidAt('cs_test_2', ['payment_status' => 'unpaid', 'payment_intent' => ['id' => 'pi_2', 'status' => 'processing']]);
        $this->message('cs_test_2');
        $this->postJson("/api/shop/public/orders/{$slow->order_number}", ['key' => $slow->accessKey()])->assertJsonPath('data.payment_processing', true)->assertJsonPath('data.can_pay_online', false);
        $this->pay($slow)->assertStatus(409);
        $this->sessions['cs_test_2']['payment_intent'] = ['id' => 'pi_2', 'status' => 'requires_payment_method'];
        $this->message('cs_test_2', 'checkout.session.async_payment_failed');
        $this->postJson("/api/shop/public/orders/{$slow->order_number}", ['key' => $slow->accessKey()])->assertJsonPath('data.payment_status', 'failed')->assertJsonPath('data.can_pay_online', true);
    }

    /**
     * @description The list of the orders with a payment to settle is the one the notification counts.
     * @input An order with a duplicate payment, one without; the preset; then the payment returned.
     * @output The first order only; nothing.
     */
    public function test_list_of_orders_to_settle(): void
    {
        [$order] = [$this->cardOrder(), $this->cardOrder()];
        $payment = ShopPayment::create(['order_id' => $order->id, 'amount' => 10, 'currency' => 'CZK', 'status' => ShopPayment::PAID, 'problem' => ShopPayment::PROBLEM_DUPLICATE]);
        $this->signIn($this->userWith(['shop-orders-view']));
        $ids = fn () => array_column($this->getJson('/api/shop/orders?preset=payments_to_settle')->assertOk()->json('data'), 'id');
        $this->assertSame([$order->id], $ids());
        $payment->update(['refunded_amount' => 10]);
        $this->assertSame([], $ids());
    }

    /**
     * @description A gateway that refuses or does not answer never breaks the order, and its answer is told to nobody.
     * @input The gateway answers 503, then 401; then it works.
     * @output 502 without the detail and failed attempts; then a payment page.
     */
    public function test_gateway_down(): void
    {
        $order = $this->cardOrder();
        foreach ([503, 401] as $status) {
            $this->gateway = $status;
            $answer = $this->pay($order)->assertStatus(502);
            $this->assertStringNotContainsString('secret detail', $answer->getContent());
        }
        $this->assertSame(['failed', 'failed'], $order->payments()->pluck('status')->all());
        $this->gateway = 200;
        $this->pay($order)->assertOk();
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    /**
     * @description The checkout: the card is offered from the smallest amount of the gateway, the order says to go on to the payment; a
     *   free order is paid at once and nobody is asked for money.
     * @input Goods for 0.40 EUR and for 121 EUR, pickup free of charge; a coupon for everything.
     * @output No card in the quote and 422; pay_online true, pending; paid, pay_online false.
     */
    public function test_checkout(): void
    {
        $this->fakeCaptcha();
        $card = $this->paymentMethod(['code' => 'stripe_card', 'name' => 'Card']);
        $shipping = $this->shippingMethod(['base_price' => 0]);
        $small = $this->product([], ['price_eur_without_vat' => 0.33, 'price_eur_with_vat' => 0.4]);
        $goods = $this->product();
        $line = fn ($product) => [['product_id' => $product->id, 'quantity' => 1]];
        $send = fn ($product, float $total, array $more = []) => $this->postJson('/api/shop/checkout/create-order', $more + ['email' => 'eva@example.com', 'first_name' => 'Eva', 'last_name' => 'Nova', 'phone' => '777111222', 'address' => 'Main 1', 'city' => 'Praha',
            'postal_code' => '11000', 'country' => 'CZ', 'payment_method_id' => $card->id, 'shipping_method_id' => $shipping->id, 'terms_accepted' => true, 'items' => $line($product), 'total_amount' => $total] + $this->captcha());

        $this->postJson('/api/shop/checkout/quote', ['items' => $line($small)])->assertOk()->assertJsonPath('data.payment_methods', []);
        $this->postJson('/api/shop/checkout/quote', ['items' => $line($goods)])->assertOk()->assertJsonPath('data.payment_methods.0.id', $card->id);
        $send($small, 0.4)->assertStatus(422)->assertJsonValidationErrors(['payment_method_id']);
        $send($goods, 121)->assertCreated()->assertJsonPath('meta.pay_online', true)->assertJsonPath('data.payment_status', 'pending');
        $this->coupon(['code' => 'ALL', 'discount_type' => 'percent', 'discount_value' => 100]);
        $send($goods, 0, ['coupon_code' => 'ALL'])->assertCreated()->assertJsonPath('meta.pay_online', false)->assertJsonPath('data.payment_status', 'paid');
        $this->assertSame([], $this->sessions);
    }
}
