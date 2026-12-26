<?php

/**
 * @file OrderMoneyTest.php
 * @path api/tests/Apps/Shop/Feature/OrderMoneyTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of money and pieces an order must not lose or count twice: a refund before the price is lowered, returned and
 *   canceled orders that stay paid, an order opened again, a coupon put on by hand, an order without lines, deleting a paid order, a
 *   withdrawal settled without money, and pieces of a product that gets its first variants.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Support\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description Money and stock of orders that do not go the usual way.
 */
class OrderMoneyTest extends TestCase
{
    use ShopFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update', 'shop-orders-delete', 'shop-products-view', 'shop-products-update', 'shop-withdrawals-view', 'shop-withdrawals-update']));
    }

    /** @description A paid order of some pieces for 121. */
    private function paid(ShopProduct $product, int $pieces, array $more = []): ShopOrder
    {
        return $this->order(null, $more + ['payment_status' => 'paid', 'final_amount' => 121 * $pieces], [[$product, $pieces]]);
    }

    private function step(ShopOrder $order, string $step, array $more = []): TestResponse
    {
        return $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => $step] + $more);
    }

    /** @description Changes the pieces of the only line. */
    private function pieces(ShopOrder $order, int $pieces, array $more = []): TestResponse
    {
        $line = $order->items()->sole();

        return $this->putJson("/api/shop/orders/{$order->id}", ['items' => [['id' => $line->id, 'product_id' => $line->product_id, 'quantity' => $pieces, 'unit_price' => 121]], 'unusual_confirmed' => true] + $more);
    }

    /**
     * @description Money returned first and the order lowered after it is not owed once more; for a refund with another reason (a complaint) it is.
     * @input  Paid 2 pieces, refund 121, lowered to 1 piece; the same with count_refund false; lowered without a refund.
     * @output amount_due 0 and refund_beyond_price 121 before the edit; -121; -121.
     */
    public function test_an_earlier_refund_covers_a_lowered_price(): void
    {
        $order = $this->paid($this->product(), 2);
        $this->step($order, 'refund', ['amount' => 121])->assertOk()->assertJsonPath('data.refund_beyond_price', 121);
        $this->pieces($order, 1)->assertOk()->assertJsonPath('data.amount_due', 0)->assertJsonPath('data.refund_beyond_price', 0);

        $other = $this->paid($this->product(), 2);
        $this->step($other, 'refund', ['amount' => 121])->assertOk();
        $this->pieces($other, 1, ['count_refund' => false])->assertOk()->assertJsonPath('data.amount_due', -121);
        $this->pieces($this->paid($this->product(), 2), 1)->assertOk()->assertJsonPath('data.amount_due', -121);
    }

    /**
     * @description A returned order that is still paid is among those to settle until its money goes back or the shop closes it.
     * @input  Shipped paid order, all returned; close_money; a pending order canceled.
     * @output to settle 1; money_settled_at, to settle 0, no step close_money; payment unpaid.
     */
    public function test_an_ended_order_is_settled_or_closed(): void
    {
        $order = $this->paid($this->product(), 1, ['status' => 'shipped']);
        $this->postJson("/api/shop/orders/{$order->id}/return", ['items' => [['id' => $order->items()->sole()->id, 'restock' => 1, 'discard' => 0]], 'set_returned' => true])->assertOk()
            ->assertJsonPath('data.status', 'returned');
        $this->assertSame([$order->id], ShopOrder::toSettle()->pluck('id')->all());
        $this->step($order, 'close_money')->assertOk()->assertJsonPath('data.payment_status', 'paid');
        $this->assertNotNull($order->fresh()->money_settled_at);
        $this->assertSame(0, ShopOrder::toSettle()->count());
        $this->step($order, 'close_money')->assertStatus(422)->assertJsonPath('error_code', 'SHOP_STEP_IMPOSSIBLE');

        $waiting = $this->order(null, [], [[$this->product(), 1]]);
        $this->step($waiting, 'cancel')->assertOk()->assertJsonPath('data.payment_status', 'unpaid');
    }

    /**
     * @description An order opened again waits for its payment and no longer says it was canceled by the buyer.
     * @input  Order canceled by the buyer with a reason, set back to confirmed.
     * @output payment pending; no reason, no canceled_by_buyer_at.
     */
    public function test_an_order_opened_again_is_not_canceled(): void
    {
        $order = $this->order(null, ['status' => 'canceled', 'cancel_reason' => 'Changed my mind', 'canceled_by_buyer_at' => now()], [[$this->product(), 1]]);
        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'confirmed', 'unusual_confirmed' => true])->assertOk()->assertJsonPath('data.payment_status', 'pending');
        $this->assertSame([null, null], [$order->fresh()->cancel_reason, $order->fresh()->canceled_by_buyer_at]);
    }

    /**
     * @description The administrator is told why a coupon does not hold and that an order keeps at least one line.
     * @input  A coupon for one use per customer the customer has used; a coupon with a high minimum; deleting the only line.
     * @output 422 SHOP_ORDER_COUPON twice; 422 SHOP_ORDER_EMPTY and the line stays.
     */
    public function test_a_coupon_and_the_last_line_are_checked(): void
    {
        $once = $this->coupon(['code' => 'ONCE', 'max_usage_per_customer' => 1]);
        $high = $this->coupon(['code' => 'HIGH', 'min_order_amount' => 1000]);
        $this->order(null, ['customer_email' => 'eva@example.com', 'coupon_id' => $once->id], [[$this->product(), 1]]);
        $order = $this->order(null, ['customer_email' => 'eva@example.com'], [[$this->product(), 1]]);
        foreach ([$once, $high] as $coupon) {
            $this->putJson("/api/shop/orders/{$order->id}", ['coupon_id' => $coupon->id])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_ORDER_COUPON');
        }
        $this->putJson("/api/shop/orders/{$order->id}", ['delete_items' => [$order->items()->sole()->id]])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_ORDER_EMPTY');
        $this->assertSame([null, 1], [$order->fresh()->coupon_id, $order->items()->count()]);
    }

    /**
     * @description A paid order goes to the trash only when the administrator confirms it, a pending one at once.
     */
    public function test_a_paid_order_is_deleted_only_when_confirmed(): void
    {
        $paid = $this->paid($this->product(), 1);
        $this->deleteJson("/api/shop/orders/{$paid->id}")->assertStatus(409)->assertJsonPath('error_code', 'SHOP_ORDER_DELETE_KEPT');
        $this->assertNotSoftDeleted($paid);
        $this->deleteJson("/api/shop/orders/{$paid->id}?confirmed=1")->assertNoContent();
        $this->deleteJson('/api/shop/orders/' . $this->order(null, [], [[$this->product(), 1]])->id)->assertNoContent();
    }

    /**
     * @description A withdrawal of a paid order is not settled in silence while the money is still in the shop.
     * @input  Resolve; resolve with money_confirmed; another one after a refund.
     * @output 409 SHOP_WITHDRAWAL_MONEY; 200; 200.
     */
    public function test_a_withdrawal_without_returned_money_is_confirmed(): void
    {
        $withdrawal = fn (ShopOrder $order) => ShopWithdrawal::create(['order_id' => $order->id, 'order_number' => $order->order_number, 'name' => 'Eva', 'email' => 'eva@example.com']);
        $kept = $withdrawal($this->paid($this->product(), 1, ['status' => 'delivered']));
        $this->putJson("/api/shop/withdrawals/{$kept->id}", ['status' => 'resolved'])->assertStatus(409)->assertJsonPath('error_code', 'SHOP_WITHDRAWAL_MONEY');
        $this->putJson("/api/shop/withdrawals/{$kept->id}", ['status' => 'resolved', 'money_confirmed' => true])->assertOk();

        $order = $this->paid($this->product(), 1, ['status' => 'delivered']);
        $this->step($order, 'refund')->assertOk();
        $this->putJson('/api/shop/withdrawals/' . $withdrawal($order)->id, ['status' => 'resolved'])->assertOk();
    }

    /**
     * @description The first variants of a product take over its pieces and its open orders; pieces nobody has taken are written off only when
     *   the administrator agrees; pieces that come back to a deleted variant are reported.
     * @input  Product with 7 pieces and an order of 3; variants with 5, then with 7 for the second variant; the order canceled; the variant
     *   deleted with its pieces, listed by the preset.
     * @output waiting_pieces 3; 409 SHOP_STOCK_SPLIT with 2; the line belongs to the second variant and its pieces return there; in the list.
     */
    public function test_first_variants_take_over_pieces_and_orders(): void
    {
        $product = $this->product(['name' => 'Shirt', 'stock_quantity' => 7]);
        $order = $this->order(null, [], [[$product, 3]]);
        $prices = ['vat_rate' => 21, 'price_eur_with_vat' => 121];
        $save = fn (int $small, int $large, array $more = []) => $this->putJson("/api/shop/products/{$product->id}", $more + ['name' => 'Shirt', 'category_id' => $product->category_id, 'is_active' => true, 'prices' => $prices,
            'variants' => [['variant_name' => 'S', 'stock_quantity' => $small, 'prices' => $prices], ['variant_name' => 'L', 'stock_quantity' => $large, 'prices' => $prices]]]);

        $this->getJson("/api/shop/products/{$product->id}")->assertOk()->assertJsonPath('data.waiting_pieces', 3);
        $save(5, 0)->assertStatus(409)->assertJsonPath('error_code', 'SHOP_STOCK_SPLIT')->assertJsonPath('pieces', 2);
        $this->assertSame(0, $product->variants()->count());
        $save(3, 4, ['orders_variant' => 1])->assertOk();
        $large = $product->variants()->where('variant_name', 'L')->sole();
        $this->assertSame([$large->id, 0], [$order->items()->sole()->product_variant_id, Stock::waitingWithoutVariant($product->id)]);

        $this->step($order, 'cancel')->assertOk();
        $this->assertSame([7, 10], [$large->fresh()->stock_quantity, $product->fresh()->stock_quantity]);
        $this->assertSame([], $this->getJson('/api/shop/products?preset=stranded_stock')->json('data'));
        DB::table('shop_product_variants')->where('id', $large->id)->update(['deleted_at' => now()]);
        $this->assertSame([$product->id], $this->getJson('/api/shop/products?preset=stranded_stock')->json('data.*.id'));
    }
}
