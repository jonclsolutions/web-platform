<?php

/**
 * @file OnlineRefundTest.php
 * @path api/tests/Apps/Shop/Feature/OnlineRefundTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the refunds of online payments: whole and partial ones, lost answers, refunds made at the gateway, disputes.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures; a stand-in of the gateway (Http::fake), nothing leaves the test.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopPaymentRefund;
use App\Apps\Shop\Models\ShopSiteSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\InteractsWithAccounts;
use Tests\TestCase;

/**
 * @description POST shop/orders/{id}/payments/{payment}/refund; OnlineRefunds.
 */
class OnlineRefundTest extends TestCase
{
    use ShopFixtures;
    use InteractsWithAccounts;

    /** @var array<string, array<string, mixed>> Refunds of the stand-in by the key of the request. */
    private array $refunds = [];

    /** @var int|null What the stand-in answers with: null = it works, 0 = the answer is lost after the refund was made, otherwise a status. */
    private ?int $gateway = null;

    /** @description The shop and the stand-in of the gateway, which returns the money of one key once. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        ShopSiteSetting::create(['is_shop_active' => true]);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/refunds*' => function (Sent $request) {
            if ($request->method() === 'GET') {
                return Http::response(['data' => array_reverse(array_values($this->refunds))]);
            }
            if ($this->gateway) {
                return Http::response(['error' => ['code' => 'charge_already_refunded']], $this->gateway);
            }
            $data = $request->data();
            $key = $request->header('Idempotency-Key')[0];
            $this->refunds[$key] ??= ['id' => 're_' . (count($this->refunds) + 1), 'status' => 'succeeded', 'amount' => (int) $data['amount'], 'metadata' => $data['metadata']];
            if ($this->gateway === 0) {
                throw new ConnectionException('timeout');
            }

            return Http::response($this->refunds[$key]);
        }]);
    }

    /**
     * @description An order paid online with its payment.
     * @param array<string, mixed> $payment Columns of the payment.
     * @param array<string, mixed> $order Columns of the order.
     * @return array{0: ShopOrder, 1: ShopPayment}
     */
    private function paid(array $payment = [], array $order = []): array
    {
        $method = \App\Apps\Shop\Models\ShopPaymentMethod::where('code', 'stripe_card')->first() ?? $this->paymentMethod(['code' => 'stripe_card', 'name' => 'Card']);
        $order = $this->order(null, $order + ['customer_email' => 'eva@example.com', 'final_amount' => 100, 'currency' => 'CZK', 'status' => 'confirmed', 'payment_status' => 'paid', 'payment_method_id' => $method->id], [[$this->product(), 1]]);

        return [$order, ShopPayment::create($payment + ['order_id' => $order->id, 'gateway_transaction_id' => "cs_{$order->id}", 'intent_id' => "pi_{$order->id}", 'amount' => 100, 'currency' => 'CZK', 'status' => 'paid', 'paid_at' => now()])];
    }

    /**
     * @description Returns money after the password.
     * @param ShopPayment $payment The payment.
     * @param array<string, mixed> $body Body.
     * @return \Illuminate\Testing\TestResponse
     */
    private function refund(ShopPayment $payment, array $body)
    {
        $this->confirmPassword("shop-refund:{$payment->id}");

        return $this->postJson("/api/shop/orders/{$payment->order_id}/payments/{$payment->id}/refund", $body);
    }

    /**
     * @description A part of the money, then the rest; the buyer is told the returned amount; more than is left is refused.
     * @input 30.50 with a note and an e-mail; 70 (too much); 69.50; 1.
     * @output The gateway gets 3050 and 6950; the order stays paid, then refunded; e-mail with 30.50; 422 ×2; who returned it.
     */
    public function test_partial_and_whole_refund(): void
    {
        [$order, $payment] = $this->paid();
        $user = $this->signIn($this->userWith(['shop-orders-view', 'shop-payments-refund']));

        $this->refund($payment, ['amount' => 30.5, 'note' => 'Broken lid', 'notify' => true])->assertOk()->assertJsonPath('meta.notified', true)->assertJsonPath('meta.refund', 'succeeded')
            ->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.payments.0.refunded_amount', 30.5)->assertJsonPath('data.payments.0.refundable', 69.5)
            ->assertJsonPath('data.payments.0.refunds.0.note', 'Broken lid')->assertJsonPath('data.payments.0.refunds.0.created_by', $user->user_email);
        Mail::assertQueued(ShopOrderProgress::class, fn (ShopOrderProgress $mail) => str_contains($mail->render(), '30,50'));
        $this->assertShopLog('payment_refund', "Returned 30.5 CZK of order {$order->order_number} (succeeded).");

        $this->refund($payment, ['amount' => 70])->assertStatus(422)->assertJsonValidationErrors(['amount']);
        $this->refund($payment, ['amount' => 69.5])->assertOk()->assertJsonPath('data.payment_status', 'refunded')->assertJsonPath('data.payments.0.refundable', 0);
        $this->refund($payment, ['amount' => 1])->assertStatus(422);
        $this->assertSame([3050, 6950], array_column(array_values($this->refunds), 'amount'));
        Mail::assertQueuedCount(1);
    }

    /**
     * @description A lower price of an order paid online: the difference goes back only through the gateway and settles the order; a refund that fails is owed again.
     * @input Paid 100, the price 80; the step by hand; a refund of 20; the gateway says it failed.
     * @output Due −20; 422; due 0, returned 20, still paid, spent 80; due −20 again.
     */
    public function test_difference_of_an_online_payment(): void
    {
        [$order, $payment] = $this->paid();
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update', 'shop-payments-refund']));
        $order->update(['final_amount' => 80]);
        $this->assertEquals(-20, $order->fresh()->amount_due);

        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'settle'])->assertStatus(422);
        $this->refund($payment, ['amount' => 20])->assertOk()->assertJsonPath('data.amount_due', 0)->assertJsonPath('data.refunded_amount', 20)->assertJsonPath('data.payment_status', 'paid');

        $key = array_key_first($this->refunds);
        $this->refunds[$key]['status'] = 'failed';
        app(\App\Apps\Shop\Services\OnlineRefunds::class)->sync($payment->fresh());
        $this->assertEquals([0, -20], array_values($order->fresh()->only(['refunded_amount', 'amount_due'])));
    }

    /**
     * @description SECURITY: money leaves only with the permission and the password; a payment of another order, an unpaid one and wrong
     *   amounts are refused; the plain step "refunded" does not pretend a refund.
     * @input Without the permission; without the password; a foreign payment; an open payment; 0, -5, 1.234; the step refund.
     * @output 403; 403 PASSWORD_CONFIRMATION_REQUIRED with the scope; 404; 422 ×5; nothing sent to the gateway.
     */
    public function test_refusals(): void
    {
        [$order, $payment] = $this->paid();
        [$other] = $this->paid();
        [, $open] = $this->paid(['status' => 'open', 'intent_id' => null]);
        $url = "/api/shop/orders/{$order->id}/payments/{$payment->id}/refund";

        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $this->postJson($url, ['amount' => 1])->assertStatus(403);
        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'refund'])->assertStatus(422)->assertJsonValidationErrors(['step']);

        $this->signIn($this->userWith(['shop-payments-refund']));
        $this->postJson($url, ['amount' => 1])->assertStatus(403)->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED')->assertJsonPath('scope', "shop-refund:{$payment->id}");
        $this->postJson("/api/shop/orders/{$other->id}/payments/{$payment->id}/refund", ['amount' => 1])->assertNotFound();
        $this->refund($open, ['amount' => 1])->assertStatus(422);
        foreach ([0, -5, 1.234, 'x'] as $amount) {
            $this->postJson($url, ['amount' => $amount])->assertStatus(422)->assertJsonValidationErrors(['amount']);
        }
        $this->assertSame([], $this->refunds);
        $this->assertSame(0, ShopPaymentRefund::count());
    }

    /**
     * @description The gateway refuses: nothing is returned and the whole amount can be tried again.
     * @input Status 400, then 401.
     * @output 422 SHOP_REFUND_REFUSED / SHOP_REFUND_KEY; failed refunds, refunded 0, the order stays paid.
     */
    public function test_gateway_refuses(): void
    {
        [$order, $payment] = $this->paid();
        $this->signIn($this->userWith(['shop-payments-refund']));
        foreach ([400 => 'SHOP_REFUND_REFUSED', 401 => 'SHOP_REFUND_KEY'] as $status => $code) {
            $this->gateway = $status;
            $this->refund($payment, ['amount' => 100])->assertStatus(422)->assertJsonPath('error_code', $code);
        }
        $this->assertSame(['failed', 'failed'], $payment->refunds()->pluck('status')->all());
        $this->assertSame(['0.00', 'paid'], [$payment->fresh()->refunded_amount, $order->fresh()->payment_status]);
    }

    /**
     * @description A lost answer does not return the money twice: the refund waits, blocks the same money and is sent again with its key.
     * @input The gateway returns the money and its answer is lost; the rest over the limit; the scheduler when it works again. Another
     *   one without an answer for a day.
     * @output pending; 422; succeeded, one refund at the gateway; the old one failed with a log row and the money free again.
     */
    public function test_lost_answer(): void
    {
        [$order, $payment] = $this->paid();
        $this->signIn($this->userWith(['shop-payments-refund']));
        $this->gateway = 0;
        $this->refund($payment, ['amount' => 60])->assertOk()->assertJsonPath('meta.refund', 'pending');
        $this->refund($payment, ['amount' => 60])->assertStatus(422);
        $this->gateway = null;
        $this->artisan('shop:sync-payments')->assertSuccessful();
        $this->assertSame([['re_1', 'succeeded', '60.00']], $payment->refunds()->get()->map(fn ($r) => [$r->gateway_refund_id, $r->status, $r->amount])->all());
        $this->assertCount(1, $this->refunds);

        [$lost, $other] = $this->paid();
        $this->gateway = 503;
        $this->refund($other, ['amount' => 100])->assertOk()->assertJsonPath('data.payment_status', 'refunded');
        $this->travel(24)->hours();
        $this->refunds = [];
        $this->artisan('shop:sync-payments')->assertSuccessful();
        $this->assertSame(['failed', '0.00', 'paid'], [$other->refunds()->sole()->status, $other->fresh()->refunded_amount, $lost->fresh()->payment_status]);
        $this->assertShopLog('error', "The gateway did not answer the refund of 100.00 CZK of order {$lost->order_number}. Check it at the gateway.");
    }

    /**
     * @description A message of the gateway.
     * @param string $type Type of the event.
     * @param array<string, mixed> $object Object of the event.
     * @return void
     */
    private function message(string $type, array $object): void
    {
        $body = json_encode(['type' => $type, 'data' => ['object' => $object + ['receipt_email' => 'private@example.com']]]);
        $time = now()->getTimestamp();
        $this->call('POST', '/api/shop/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$body}", 'whsec_shop')], $body)->assertOk();
    }

    /**
     * @description A refund made in the administration of the gateway gets to the order, a refused one makes it paid again.
     * @input charge.refunded with the whole amount, twice; the bank refuses it later; a message of an unknown payment.
     * @output refunded with one refund and a log row without the data of the buyer; paid again with 0 returned.
     */
    public function test_refunds_made_at_the_gateway(): void
    {
        [$order, $payment] = $this->paid();
        $this->refunds['x'] = ['id' => 're_9', 'status' => 'succeeded', 'amount' => 10000, 'metadata' => []];
        $this->message('charge.refunded', ['id' => 'ch_1', 'payment_intent' => $payment->intent_id]);
        $this->message('charge.refunded', ['id' => 'ch_1', 'payment_intent' => $payment->intent_id]);
        $this->assertSame(['refunded', '100.00', 1], [$order->fresh()->payment_status, $payment->fresh()->refunded_amount, $payment->refunds()->count()]);
        $this->assertShopLog('payment_refund', "Returned at the gateway: 100.00 CZK of order {$order->order_number}.");
        $this->assertStringNotContainsString('private@example.com', json_encode(\Illuminate\Support\Facades\DB::table('shop_logs')->get()));

        $this->refunds['x']['status'] = 'failed';
        $this->message('refund.failed', ['id' => 're_9', 'payment_intent' => $payment->intent_id]);
        $this->assertSame(['paid', '0.00'], [$order->fresh()->payment_status, $payment->fresh()->refunded_amount]);
        $this->message('charge.refunded', ['id' => 'ch_2', 'payment_intent' => 'pi_other']);
    }

    /**
     * @description A dispute waits for the shop until the bank decides; a returned duplicate payment does not touch the paid order.
     * @input Dispute created, then won; another one lost; a duplicate payment returned.
     * @output 1 to settle, 0; lost: nothing to settle and nothing to return; the order stays paid.
     */
    public function test_disputes_and_duplicates(): void
    {
        [, $payment] = $this->paid();
        $dispute = fn (string $type, string $status) => $this->message("charge.dispute.{$type}", ['id' => 'dp_1', 'payment_intent' => $payment->intent_id, 'status' => $status]);
        $dispute('created', 'needs_response');
        $this->assertSame(['dispute', 1], [$payment->fresh()->problem, ShopPayment::toSettle()->count()]);
        $dispute('closed', 'won');
        $this->assertSame([null, 0], [$payment->fresh()->problem, ShopPayment::toSettle()->count()]);
        $dispute('closed', 'lost');
        $this->assertSame(['lost', 0, 0.0], [$payment->fresh()->problem, ShopPayment::toSettle()->count(), $payment->fresh()->refundable()]);

        [$order, $duplicate] = $this->paid(['problem' => 'duplicate']);
        $this->signIn($this->userWith(['shop-payments-refund']));
        $this->assertSame(1, ShopPayment::toSettle()->count());
        $this->refund($duplicate, ['amount' => 100])->assertOk()->assertJsonPath('data.payment_status', 'paid');
        $this->assertSame([0, 'paid'], [ShopPayment::toSettle()->count(), $order->fresh()->payment_status]);
    }
}
