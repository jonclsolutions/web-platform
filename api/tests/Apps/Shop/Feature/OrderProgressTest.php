<?php

/**
 * @file OrderProgressTest.php
 * @path api/tests/Apps/Shop/Feature/OrderProgressTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the course of an order: the possible steps, their dates, stock and payment, the
 *   e-mails to the buyer, two administrators at once, documents that must be kept and the migration.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description POST /api/shop/orders/{id}/advance and what follows from it.
 */
class OrderProgressTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description Does a step.
     * @param ShopOrder $order The order.
     * @param string $step Step.
     * @param array<string, mixed> $more Details.
     * @return \Illuminate\Testing\TestResponse
     */
    private function step(ShopOrder $order, string $step, array $more = [])
    {
        return $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => $step] + $more);
    }

    /**
     * @description The usual course: only the steps that make sense are offered, each stamps its date; the parcel number is
     *   turned into the link of the carrier and mailed with it.
     * @input Pending order by a carrier with an address with {T}: pay, confirm, ship with a number and an e-mail, deliver, ship again.
     * @output steps of every state; paid_at, shipped_at, delivered_at; link with the encoded number; one e-mail "shipped"; 422; log.
     */
    public function test_usual_course(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $order = $this->order(null, ['customer_email' => 'eva@example.com', 'payment_method_id' => $this->paymentMethod()->id,
            'shipping_method_id' => $this->shippingMethod(['tracking_url' => 'https://carrier.example/?id={T}'])->id], [[$this->product(), 1]]);
        $this->getJson("/api/shop/orders/{$order->id}")->assertOk()->assertJsonPath('data.steps', ['pay', 'confirm', 'process', 'ship', 'cancel']);

        $this->step($order, 'pay')->assertOk()->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('meta.notified', false);
        $this->step($order, 'confirm')->assertOk()->assertJsonPath('data.steps', ['process', 'ship', 'refund', 'cancel']);
        $this->step($order, 'ship', ['tracking_number' => 'AB 1', 'notify' => true])->assertOk()->assertJsonPath('data.status', 'shipped')
            ->assertJsonPath('data.tracking_url', 'https://carrier.example/?id=AB%201')->assertJsonPath('meta.notified', true);
        Mail::assertQueued(ShopOrderProgress::class, fn ($mail) => $mail->kind === 'shipped' && $mail->hasTo('eva@example.com')
            && str_contains($mail->render(), 'https://carrier.example/?id=AB%201') && str_contains($mail->render(), 'Číslo zásilky'));
        Mail::assertQueuedCount(1);
        $this->step($order, 'deliver')->assertOk()->assertJsonPath('data.steps', ['refund']);
        $fresh = $order->fresh();
        $this->assertNotContains(null, [$fresh->paid_at, $fresh->shipped_at, $fresh->delivered_at]);
        $this->step($order, 'ship')->assertStatus(422)->assertJsonValidationErrors(['step']);
        $this->step($order, 'fly')->assertStatus(422);
        $this->assertShopLog('payment', 'pay');

        $this->signIn($this->userWith(['shop-orders-view']));
        $this->step($order, 'refund')->assertStatus(403);
    }

    /**
     * @description Pickup in the store: the e-mail says it is ready, the goods can be handed over at once and the cash is paid by it.
     * @input Pending order with the store pickup and cash: ship with an e-mail; another one delivered at once as paid.
     * @output e-mail "ready" without a tracking; delivered, paid, both dates.
     */
    public function test_store_pickup_and_cash(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $attributes = ['customer_email' => 'eva@example.com', 'payment_method_id' => $this->paymentMethod(['code' => 'cash', 'name' => 'Cash'])->id,
            'shipping_method_id' => $this->shippingMethod(['shipping_type' => 'store', 'name' => 'Store'])->id];
        $ready = $this->order(null, $attributes, [[$this->product(), 1]]);
        $this->step($ready, 'ship', ['notify' => true])->assertOk()->assertJsonPath('data.store_pickup', true)->assertJsonPath('data.paid_at_handover', true);
        Mail::assertQueued(ShopOrderProgress::class, fn ($mail) => $mail->kind === 'ready' && str_contains($mail->render(), 'připravená') && !str_contains($mail->render(), 'Sledovat'));

        $direct = $this->order(null, $attributes, [[$this->product(), 1]]);
        $this->step($direct, 'deliver', ['paid' => true])->assertOk()->assertJsonPath('data.status', 'delivered')->assertJsonPath('data.payment_status', 'paid');
        $this->assertNotContains(null, [$direct->fresh()->paid_at, $direct->fresh()->shipped_at]);
    }

    /**
     * @description A cancellation gives the pieces and the coupon back and tells the reason; the refund is its own step.
     * @input Paid order P×2 (stock 5) with a coupon used once: cancel with a reason and an e-mail, refund with an e-mail.
     * @output stock 7, coupon 0, e-mails with the reason / the amount; refunded, paid_at stays.
     */
    public function test_cancellation_and_refund(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $p = $this->product(['stock_quantity' => 5]);
        $coupon = $this->coupon(['usage_count' => 1]);
        $order = $this->order(null, ['customer_email' => 'eva@example.com', 'payment_status' => 'paid', 'coupon_id' => $coupon->id, 'final_amount' => 242], [[$p, 2]]);
        $this->step($order, 'cancel', ['reason' => 'Vyprodáno <b>', 'notify' => true])->assertOk()->assertJsonPath('data.cancel_reason', 'Vyprodáno <b>')->assertJsonPath('data.steps', ['refund', 'close_money']);
        $this->assertSame([7, 0], [$p->fresh()->stock_quantity, (int) $coupon->fresh()->usage_count]);
        Mail::assertQueued(ShopOrderProgress::class, fn ($mail) => $mail->kind === 'cancellation' && str_contains($mail->render(), 'Vyprodáno &lt;b&gt;'));
        $this->step($order, 'refund', ['notify' => true])->assertOk()->assertJsonPath('data.steps', []);
        Mail::assertQueued(ShopOrderProgress::class, fn ($mail) => $mail->kind === 'refunded' && str_contains($mail->render(), "242,00\u{00A0}€"));
        $this->assertNotNull($order->fresh()->paid_at);
    }

    /**
     * @description The form: dates follow the states also there and go back with them; an order changed meanwhile by somebody else is
     *   not overwritten.
     * @input PUT delivered + paid; PUT processing + pending; PUT with an old opened_at; with the present one.
     * @output three dates; none; 409 SHOP_ORDER_CHANGED and nothing changed; 200.
     */
    public function test_form_dates_and_parallel_edit(): void
    {
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $order = $this->order(null, [], [[$this->product(), 1]]);
        $dates = fn () => array_map(fn ($c) => $order->fresh()->{$c} !== null, ['paid_at', 'shipped_at', 'delivered_at']);
        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'delivered', 'payment_status' => 'paid'])->assertOk();
        $this->assertSame([true, true, true], $dates());
        $opened = $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'processing', 'payment_status' => 'pending', 'unusual_confirmed' => true])->assertOk()->json('data.updated_at');
        $this->assertSame([false, false, false], $dates());

        $this->putJson("/api/shop/orders/{$order->id}", ['notes' => 'Mine', 'opened_at' => '2020-01-01T00:00:00Z'])->assertStatus(409)->assertJsonPath('error_code', 'SHOP_ORDER_CHANGED');
        $this->assertNull($order->fresh()->notes);
        $this->putJson("/api/shop/orders/{$order->id}", ['notes' => 'Mine', 'opened_at' => $opened])->assertOk()->assertJsonPath('data.notes', 'Mine');
    }

    /**
     * @description An unusual change of the states in the form has to be confirmed; the usual ones and other edits do not.
     * @input An unpaid transfer: confirmed; shipped; the same confirmed; a note; canceled; processing; paid then pending; returned before it left;
     *   canceled then opened again; cash on delivery shipped.
     * @output 200; 409 with unpaid and nothing changed; 200 and the log says it; 200; 409 canceled_sent; 409 back; 409 payment_back; 409 returned_unsent;
     *   409 reopened; 200.
     */
    public function test_unusual_changes_are_confirmed(): void
    {
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $lamp = $this->product(['stock_quantity' => 50]);
        $order = $this->order(null, ['payment_status' => 'pending'], [[$lamp, 1]]);
        $put = fn (array $data, $of = null) => $this->putJson('/api/shop/orders/' . ($of ?? $order)->id, $data);
        $refused = fn (array $data, array $changes, $of = null) => $put($data, $of)->assertStatus(409)->assertJsonPath('error_code', 'SHOP_ORDER_UNUSUAL')->assertJsonPath('changes', $changes);

        $put(['status' => 'confirmed'])->assertOk();
        $refused(['status' => 'shipped', 'notes' => 'x'], ['unpaid']);
        $this->assertSame(['confirmed', null], [$order->fresh()->status, $order->fresh()->notes]);
        $put(['status' => 'shipped', 'unusual_confirmed' => true])->assertOk()->assertJsonPath('data.status', 'shipped');
        $this->assertShopLog('update', '(confirmed: unpaid)');
        $put(['notes' => 'x', 'status' => 'shipped'])->assertOk();
        $refused(['status' => 'canceled'], ['canceled_sent']);
        $refused(['status' => 'processing'], ['back']);
        $put(['payment_status' => 'paid'])->assertOk();
        $refused(['payment_status' => 'pending'], ['payment_back']);
        $put(['payment_status' => 'refunded'])->assertOk();

        $other = $this->order(null, [], [[$lamp, 1]]);
        $refused(['status' => 'returned'], ['returned_unsent'], $other);
        $put(['status' => 'canceled'], $other)->assertOk();
        $refused(['status' => 'pending'], ['reopened'], $other);

        $cash = $this->order(null, ['payment_status' => 'pending', 'payment_method_id' => $this->paymentMethod(['code' => 'cash_on_delivery'])->id], [[$lamp, 1]]);
        $put(['status' => 'shipped'], $cash)->assertOk();
    }

    /**
     * @description The confirmation of the order tells the delivery time of the shipping, when it is filled in.
     * @input A shipping without days; 1 to 3 days; 2 to 2 days.
     * @output no row; "1–3"; "2".
     */
    public function test_delivery_time_in_the_confirmation(): void
    {
        $method = $this->shippingMethod(['delivery_days_min' => null, 'delivery_days_max' => null]);
        $order = $this->order(null, ['shipping_method_id' => $method->id], [[$this->product(), 1]]);
        $html = fn () => (new \App\Apps\Shop\Mail\ShopOrderConfirmation($order->fresh()))->render();
        $this->assertStringNotContainsString('Doba doručení', $html());
        $method->update(['delivery_days_min' => 1, 'delivery_days_max' => 3]);
        $this->assertMatchesRegularExpression('~Doba doručení ve dnech</td>\s*<td[^>]*>1–3</td>~', $html());
        $method->update(['delivery_days_min' => 2, 'delivery_days_max' => 2]);
        $this->assertMatchesRegularExpression('~Doba doručení ve dnech</td>\s*<td[^>]*>2</td>~', $html());
    }

    /**
     * @description A paid or sent order is a business document: it can go to the trash, never be deleted for good.
     * @input Paid, sent and plain order in the trash: permanent delete of the paid one; emptied trash.
     * @output 422 SHOP_ORDER_KEPT; deleted 1, kept 2; the paid one still there with its lines.
     */
    public function test_documents_are_kept(): void
    {
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-delete', 'shop-delete-permanently']));
        $p = $this->product();
        $paid = $this->order(null, ['payment_status' => 'paid'], [[$p, 1]]);
        foreach ([$paid, $this->order(null, ['status' => 'shipped'], [[$p, 1]]), $this->order(null, [], [[$p, 1]])] as $order) {
            $this->deleteJson("/api/shop/orders/{$order->id}?confirmed=1")->assertNoContent();
        }
        $this->permanently("/api/shop/orders/{$paid->id}?force_delete=1")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_ORDER_KEPT');
        $this->permanently('/api/shop/orders/force-delete-all')->assertOk()->assertJsonPath('data.deleted_count', 1)->assertJsonPath('data.skipped_count', 2);
        $this->assertSame([2, 1], [ShopOrder::withTrashed()->count(), $paid->items()->count()]);
    }

    /**
     * @description The migration separates the message of the buyer only where nobody edited the order, gives the waiting orders one payment
     *   state and completes the Czech texts without touching an edited one.
     * @input down() + up(); checkout order with a message, the same edited by an admin, unpaid and canceled unpaid orders; an own subject.
     * @output message moved / stays internal; pending / unpaid; own subject kept, the others added.
     */
    public function test_migration(): void
    {
        $settings = ShopSiteSetting::create(['is_shop_active' => true, 'order_email_labels_i18n' => ['cz' => ['shipped_subject' => 'Letí k vám']]]);
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_24_000009_shop_order_progress.php');
        $migration->down();
        $rows = array_map(fn (array $a) => $this->order(null, [])->id, [[], [], [], []]);
        $set = fn (int $i, array $values) => DB::table('shop_orders')->where('id', $rows[$i])->update($values);
        $set(0, ['notes' => 'Ring twice', 'terms_accepted_at' => now(), 'updated_by_type' => 'public']);
        $set(1, ['notes' => 'Difficult customer', 'terms_accepted_at' => now(), 'updated_by_type' => 'user']);
        $set(2, ['payment_status' => 'unpaid']);
        $set(3, ['payment_status' => 'unpaid', 'status' => 'canceled']);
        $migration->up();

        $read = fn (int $i) => DB::table('shop_orders')->find($rows[$i]);
        $this->assertSame([null, 'Ring twice', 'Difficult customer', null], [$read(0)->notes, $read(0)->customer_note, $read(1)->notes, $read(1)->customer_note]);
        $this->assertSame(['pending', 'unpaid'], [$read(2)->payment_status, $read(3)->payment_status]);
        $labels = $settings->fresh()->order_email_labels_i18n['cz'];
        $this->assertSame(['Letí k vám', ShopOrderEmailTemplate::DEFAULTS['ready_subject']], [$labels['shipped_subject'], $labels['ready_subject']]);
    }

    /**
     * @description One step for more orders: each stands alone, the ones that cannot do it are told, the buyers get their e-mails.
     * @input Two pending orders, a delivered one, one in the trash: ship with an e-mail; then deliver with the money taken over (cash on
     *   delivery and a card); a cancellation; too many orders; without the permission.
     * @output 2 done, 2 told, the delivered one refused; paid only the cash on delivery; 422 ×2; 403.
     */
    public function test_step_for_more_orders(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        [$cod, $card] = [$this->paymentMethod(['code' => 'cash_on_delivery']), $this->paymentMethod(['code' => 'stripe_card'])];
        $shipping = $this->shippingMethod();
        $order = fn (array $data = []) => $this->order(null, $data + ['customer_email' => 'eva@example.com', 'payment_method_id' => $cod->id, 'shipping_method_id' => $shipping->id], [[$this->product(), 1]]);
        [$a, $b, $sent, $gone] = [$order(), $order(['payment_method_id' => $card->id]), $order(['status' => 'delivered']), $order()];
        $gone->delete();
        $post = fn (array $data) => $this->postJson('/api/shop/orders/advance', $data);

        $post(['ids' => [$a->id, $b->id, $sent->id, $gone->id], 'step' => 'ship', 'notify' => true])->assertOk()
            ->assertExactJson(['data' => ['done' => 2, 'notified' => 2, 'refused' => [['id' => $sent->id, 'order_number' => $sent->order_number, 'reason' => 'state']], 'unpaid' => [['id' => $b->id, 'order_number' => $b->order_number]]]]);
        Mail::assertQueued(ShopOrderProgress::class, 2);
        $this->assertSame(['shipped', 'shipped'], [$a->fresh()->status, $b->fresh()->status]);
        $post(['ids' => [$a->id, $b->id], 'step' => 'deliver', 'paid' => true])->assertOk()->assertJsonPath('data.done', 2);
        $this->assertSame('paid', $a->fresh()->payment_status);
        $this->assertNotSame('paid', $b->fresh()->payment_status);

        $post(['ids' => [$a->id], 'step' => 'cancel'])->assertStatus(422)->assertJsonValidationErrors(['step']);
        $post(['ids' => range(1, 101), 'step' => 'ship'])->assertStatus(422)->assertJsonValidationErrors(['ids']);
        $this->signIn($this->userWith(['shop-orders-view']));
        $post(['ids' => [$a->id], 'step' => 'ship'])->assertForbidden();
    }
}
