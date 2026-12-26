<?php

/**
 * @file OrderDebtTest.php
 * @path api/tests/Apps/Shop/Feature/OrderDebtTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of money the shop waits for: the difference of a paid order on the page and in the e-mail of the buyer, deadlines
 *   after another payment was chosen, accepted and sent orders nobody has paid, packing and sending of unpaid orders, the e-mail to the
 *   shop, and withdrawals whose number is mistyped.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopNewOrder;
use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Services\OrderPacking;
use App\Apps\Shop\Services\UnpaidOrders;
use App\Apps\Shop\Support\PaymentQr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description What happens around an order that is not paid, or not whole.
 */
class OrderDebtTest extends TestCase
{
    use ShopFixtures;

    private ShopPaymentMethod $bank;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        ShopSiteSetting::create(['is_shop_active' => true, 'new_order_email' => 'shop@example.com']);
        Mail::fake();
        $this->bank = $this->paymentMethod(['code' => 'bank_transfer_cz', 'bank_account_number' => '19-2000145399', 'bank_account_code' => '0800', 'variable_symbol_type' => 'order_number']);
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update', 'shop-withdrawals-view', 'shop-withdrawals-update']));
    }

    /** @description An order by transfer. */
    private function transfer(array $more = []): ShopOrder
    {
        return $this->order(null, $more + ['customer_email' => 'eva@example.com', 'currency' => 'CZK', 'final_amount' => 121, 'payment_method_id' => $this->bank->id], [[$this->product(), 1]]);
    }

    private function buyer(ShopOrder $order, string $what = '', array $body = []): TestResponse
    {
        $this->travel(61)->seconds();

        return $this->postJson("/api/shop/public/orders/{$order->order_number}" . ($what ? "/{$what}" : ''), $body + ['key' => $order->accessKey()]);
    }

    /**
     * @description A higher price of a paid order: the page, the QR code and the e-mail ask for the difference only; a paid one asks for nothing.
     * @input  Paid 121, two pieces instead of one, send_confirmation.
     * @output amount_to_pay 121, account, no pay_by; QR AM:121.00; the updated confirmation with "Zbývá doplatit" and the new total.
     */
    public function test_the_buyer_is_asked_for_the_difference(): void
    {
        $order = $this->transfer(['payment_status' => 'paid', 'status' => 'confirmed']);
        $this->assertNull(PaymentQr::text($order));
        $this->buyer($order)->assertOk()->assertJsonPath('data.amount_to_pay', 0)->assertJsonPath('data.payment_details', null);
        $line = $order->items()->sole();
        $this->putJson("/api/shop/orders/{$order->id}", ['items' => [['id' => $line->id, 'product_id' => $line->product_id, 'quantity' => 2, 'unit_price' => 121]], 'unusual_confirmed' => true, 'send_confirmation' => true])
            ->assertOk()->assertJsonPath('data.amount_due', 121);

        $this->buyer($order)->assertOk()->assertJsonPath('data.amount_to_pay', 121)->assertJsonPath('data.payment_details.account', '19-2000145399/0800')->assertJsonPath('data.pay_by', null);
        $this->assertStringContainsString('*AM:121.00*', (string) PaymentQr::text($order->fresh()));
        Mail::assertQueued(ShopOrderConfirmation::class, function (ShopOrderConfirmation $mail) use ($order) {
            $html = $mail->render();

            return $mail->updated && $mail->hasTo('eva@example.com') && $mail->envelope()->subject === "Změna objednávky {$order->order_number}"
                && str_contains($html, 'Zbývá doplatit') && str_contains($html, '19-2000145399/0800') && !str_contains($html, 'Děkujeme za Vaši objednávku');
        });
        $this->putJson("/api/shop/orders/{$order->id}", ['notes' => 'x'])->assertOk();
        Mail::assertQueued(ShopOrderConfirmation::class, 1);
    }

    /**
     * @description Another payment starts the deadlines again and the buyer gets its details; it works for an accepted order too, not after the period.
     * @input  Cash on delivery changed to a transfer after 6 days, the job 2 and 8 days later; a confirmed order; one 8 days old.
     * @output e-mail, pay_by + 7 days, not canceled after 2 days, canceled after 8 with an e-mail to the shop; choices; none.
     */
    public function test_another_payment_starts_the_deadlines_again(): void
    {
        $cod = $this->paymentMethod(['code' => 'cash_on_delivery']);
        $shipping = $this->shippingMethod(['allows_cod' => true]);
        $order = $this->transfer(['payment_method_id' => $cod->id, 'shipping_method_id' => $shipping->id]);
        $order->forceFill(['payment_reminder_sent_at' => now()])->save();
        $this->travel(6)->days();
        $this->buyer($order, 'payment-method', ['payment_method_id' => $this->bank->id])->assertOk();
        $this->assertNull($order->fresh()->payment_reminder_sent_at);
        $this->assertSame(now()->addDays(7)->toDateString(), UnpaidOrders::payBy($order->fresh())->toDateString());
        Mail::assertQueued(ShopOrderConfirmation::class, fn ($mail) => $mail->updated && str_contains($mail->render(), '19-2000145399/0800'));

        $this->travel(2)->days();
        $this->artisan('shop:unpaid-orders');
        $this->assertSame('pending', $order->fresh()->status);
        $this->travel(6)->days();
        $this->artisan('shop:unpaid-orders');
        $this->assertSame('canceled', $order->fresh()->status);
        Mail::assertQueued(ShopNewOrder::class, fn ($mail) => $mail->expired && $mail->hasTo('shop@example.com') && str_contains($mail->envelope()->subject, 'zrušena') && str_contains($mail->render(), 'nezaplaceno / not paid'));

        $accepted = $this->transfer(['status' => 'confirmed', 'shipping_method_id' => $shipping->id]);
        $this->assertSame([$cod->id], $this->buyer($accepted)->json('data.payment_choices.*.id'));
        $this->travel(8)->days();
        $this->assertSame([], $this->buyer($accepted)->json('data.payment_choices'));
    }

    /**
     * @description Accepted orders by transfer and by card, and sent ones without money, are reported after their own deadlines; nothing is canceled.
     * @input  Confirmed: transfer 8 and 6 days old, card 2 days, card of today; sent: transfer 8 days, cash on delivery 8 and 15 days, paid; then the
     *   report of cash on delivery off.
     * @output held 2; sent_unpaid 2, listed by the preset; 1.
     */
    public function test_unpaid_orders_the_shop_has_accepted_or_sent(): void
    {
        [$card, $cod] = [$this->paymentMethod(['code' => 'stripe_card']), $this->paymentMethod(['code' => 'cash_on_delivery'])];
        $old = function (int $days, array $data): int {
            $order = $this->transfer($data);
            $order->forceFill(['created_at' => now()->subDays($days)] + ($order->shipped_at ? ['shipped_at' => now()->subDays($days)] : []))->saveQuietly();

            return $order->id;
        };
        $held = [$old(8, ['status' => 'confirmed']), $old(2, ['status' => 'processing', 'payment_method_id' => $card->id, 'payment_status' => 'failed'])];
        $old(6, ['status' => 'confirmed']);
        $old(0, ['status' => 'confirmed', 'payment_method_id' => $card->id]);
        $sent = [$old(8, ['status' => 'shipped']), $old(15, ['status' => 'delivered', 'payment_method_id' => $cod->id, 'payment_status' => 'cod'])];
        $old(8, ['status' => 'shipped', 'payment_method_id' => $cod->id]);
        $old(30, ['status' => 'shipped', 'payment_status' => 'paid']);

        $this->assertSame($held, ShopOrder::heldUnpaid()->orderBy('id')->pluck('id')->all());
        $this->assertEqualsCanonicalizing($sent, $this->getJson('/api/shop/orders?preset=sent_unpaid')->assertOk()->json('data.*.id'));
        ShopSiteSetting::first()->update(['sent_unpaid_days_cod' => 0]);
        $this->assertSame([$sent[0]], ShopOrder::sentUnpaid()->pluck('id')->all());
        $this->artisan('shop:unpaid-orders');
        $this->assertSame(0, ShopOrder::where('status', 'canceled')->count());
    }

    /**
     * @description The packing marks an order whose difference has not come; sending more orders tells which left without money.
     */
    public function test_packing_and_sending_tell_about_missing_money(): void
    {
        $due = $this->transfer(['payment_status' => 'paid', 'status' => 'confirmed']);
        $due->update(['final_amount' => 200]);
        $paid = $this->transfer(['payment_status' => 'paid', 'status' => 'confirmed']);
        $this->assertSame([OrderPacking::DUE, OrderPacking::READY], OrderPacking::of([$due->id, $paid->id])->pluck('state')->all());
        $this->postJson('/api/shop/orders/advance', ['ids' => [$due->id, $paid->id], 'step' => 'ship'])->assertOk()
            ->assertJsonPath('data.done', 2)->assertJsonPath('data.unpaid', [['id' => $due->id, 'order_number' => $due->order_number]]);
    }

    /**
     * @description A withdrawal with a mistyped number gets its order; what the buyer wrote stays.
     * @input  Number with one digit more; the detail; an unknown number; the right one; no number.
     * @output the order among the suggested; 422 SHOP_WITHDRAWAL_ORDER; order_id, linked_order, order_number as written; unlinked.
     */
    public function test_a_withdrawal_gets_its_order(): void
    {
        $order = $this->transfer(['payment_status' => 'pending', 'status' => 'delivered']);
        $this->order(null, ['customer_email' => 'other@example.com', 'order_number' => '1999120001']);
        $near = $this->order(null, ['customer_email' => 'other@example.com', 'order_number' => substr($order->order_number, 0, -1) . 'X']);
        $same = $this->order(null, ['customer_email' => 'Home@example.com', 'order_number' => '1888010001']);
        $withdrawal = ShopWithdrawal::create(['order_number' => $order->order_number . '9', 'name' => 'Eva', 'email' => 'home@example.com']);
        $url = "/api/shop/withdrawals/{$withdrawal->id}";
        // Of the same e-mail, then the closest number.
        $this->assertSame([$same->order_number, $order->order_number, $near->order_number], $this->getJson($url)->assertOk()->assertJsonPath('data.linked_order', null)->json('data.suggested_orders.*.order_number'));
        $this->putJson($url, ['status' => 'new', 'linked_order' => '0'])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_WITHDRAWAL_ORDER');
        $this->putJson($url, ['status' => 'new', 'linked_order' => ' #' . $order->order_number])->assertOk()->assertJsonPath('data.linked_order', $order->order_number)
            ->assertJsonPath('data.order_id', $order->id)->assertJsonPath('data.order_number', $order->order_number . '9')->assertJsonPath('data.matched', true);
        $this->putJson($url, ['status' => 'new'])->assertOk()->assertJsonPath('data.order_id', $order->id);
        $this->putJson($url, ['status' => 'new', 'linked_order' => null])->assertOk()->assertJsonPath('data.order_id', null);
    }

    /** @description The e-mail to the shop tells the state of the payment and asks for no refund of an order that cost nothing. */
    public function test_the_shop_learns_the_state_of_the_payment(): void
    {
        $this->assertStringContainsString('čeká na platbu / awaiting payment', (new ShopNewOrder($this->transfer()))->render());
        $canceled = fn (float $price) => (new ShopNewOrder($this->transfer(['status' => 'canceled', 'payment_status' => 'paid', 'final_amount' => $price]), true))->render();
        $this->assertStringContainsString('Vraťte peníze', $canceled(121));
        $this->assertStringNotContainsString('Vraťte peníze', $canceled(0));
    }
}
