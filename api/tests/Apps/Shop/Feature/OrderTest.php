<?php

/**
 * @file OrderTest.php
 * @path api/tests/Apps/Shop/Feature/OrderTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the order administration (ShopOrderController): list with
 *   filters, manual order (customer, stock, coupon rules, totals and tax), edit (customer,
 *   items only of the edited order, totals, stock on cancel / reopen), delete / restore /
 *   trash with stock restoration.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Mail\ShopOrderConfirmation;
use Illuminate\Support\Facades\Mail;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopShippingMethod;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/orders.
 */
class OrderTest extends TestCase
{
    use ShopFixtures;

    /** @var string[] All order permissions. */
    private const ALL = ['shop-orders-view', 'shop-orders-create', 'shop-orders-update', 'shop-orders-delete', 'shop-delete-permanently'];

    /** @var ShopPaymentMethod Payment method of the tests. */
    private ShopPaymentMethod $payment;

    /** @var ShopShippingMethod Shipping method of the tests (5 EUR). */
    private ShopShippingMethod $shipping;

    /**
     * @description Payment and shipping method used by the orders.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->payment = $this->paymentMethod();
        $this->shipping = $this->shippingMethod();
    }

    /**
     * @description A valid manual order body.
     * @param array<int, array<string, mixed>> $items Order lines.
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed>
     */
    private function payload(array $items, array $overrides = []): array
    {
        return array_merge([
            'email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222',
            'payment_method_id' => $this->payment->id, 'shipping_method_id' => $this->shipping->id, 'status' => 'pending', 'payment_status' => 'pending',
            'shipping_address' => 'Main 1', 'shipping_city' => 'Praha', 'shipping_postal_code' => '11000', 'shipping_country' => 'CZ', 'items' => $items,
        ], $overrides);
    }

    /**
     * @description List: permission, newest first, search (number, customer), filters (id, status
     *   list, payment status, customer, amount, dates), relation sort refused, trash, export.
     * @input A (Eva, 202610…, paid, shipped, 121, yesterday, 1 item), B (Petr, pending, 500), C trashed.
     * @output Each filter returns the expected order; items_count 1.
     */
    public function test_index(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/shop/orders')->assertStatus(403);

        $this->signIn($this->userWith(['shop-orders-view']));
        $eva = $this->customer();
        $a = $this->order($eva, ['status' => 'shipped', 'payment_status' => 'paid'], [[$this->product(), 1]]);
        $a->forceFill(['created_at' => now()->subDay()])->save();
        $b = $this->order($this->customer(['email' => 'petr@x.cz', 'first_name' => 'Petr']), ['final_amount' => 500, 'shipping_address' => 'Hill 2']);
        $this->order()->delete();

        $ids = fn (string $q) => array_column($this->getJson("/api/shop/orders?{$q}")->json('data'), 'id');
        $this->assertSame([$b->id, $a->id], $ids(''));
        $this->assertSame([$a->id], $ids('search=eva@'));
        $this->assertSame([$b->id], $ids('search=Hill'));
        $this->assertSame([$a->id], $ids("id={$a->id}&order_number=" . substr($a->order_number, 0, 6)));
        $this->assertSame([$a->id], $ids('status=shipped'));
        $this->assertSame([$b->id, $a->id], $ids('status=pending,shipped'));
        $this->assertSame([$a->id], $ids('payment_status=paid'));
        $this->assertSame([$a->id], $ids("customer_id={$eva->id}"));
        $this->assertSame([$b->id], $ids('amount_from=200'));
        $this->assertSame([$a->id], $ids('amount_to=200'));
        $this->assertSame([$a->id], $ids('date_to=' . now()->subDay()->setTimezone(config('app.display_timezone'))->toDateString()));
        $this->assertSame([$b->id], $ids('date_from=' . now()->setTimezone(config('app.display_timezone'))->toDateString()));
        $this->assertSame([$b->id, $a->id], $ids('sort_by=customer.email&sort_direction=desc'));
        $this->assertCount(1, $this->getJson('/api/shop/orders?only_trashed=1')->json('data'));
        $this->getJson("/api/shop/orders?id={$a->id}")->assertJsonPath('data.0.items_count', 1)->assertJsonPath('data.0.customer.email', 'eva@example.com');
        $this->getJson('/api/shop/orders?per_page=1')->assertJson(['meta' => ['total' => 2, 'last_page' => 2]]);
        $this->getJson('/api/shop/orders?no_pagination=1')->assertOk()->assertJsonCount(2, 'data');
    }

    /**
     * @description Manual order: new customer, stock taken from product and variant, 10 %
     *   coupon (usage counted), shipping 5 EUR, tax from the discounted lines, paid_at for a paid
     *   order, customer total spent.
     * @input Product P (10 pcs), product Q with variant V (5 pcs); items P×2 @100, Q/V×1 @50;
     *        coupon SAVE10; status confirmed, paid.
     * @output 201 total 250, discount 25, final 230, tax ≈ 39.92 (goods and shipping), 2 items (V name); P stock 8,
     *   V 4, Q 4; coupon used 1; paid_at set; customer total_spent 225.
     */
    public function test_store(): void
    {
        $this->signIn($this->userWith(['shop-orders-create']));
        $p = $this->product(['name' => 'P']);
        $q = $this->product(['name' => 'Q']);
        $v = $this->variant($q, ['variant_name' => 'V', 'stock_quantity' => 5]);
        $coupon = $this->coupon();

        $response = $this->postJson('/api/shop/orders', $this->payload([
            ['product_id' => $p->id, 'quantity' => 2, 'unit_price' => 100],
            ['product_id' => $q->id, 'product_variant_id' => $v->id, 'quantity' => 1, 'unit_price' => 50],
        ], ['coupon_id' => $coupon->id, 'status' => 'confirmed', 'payment_status' => 'paid']))->assertCreated()
            ->assertJsonPath('data.total_amount', 250)->assertJsonPath('data.discount_amount', 25)->assertJsonPath('data.shipping_amount', 5)
            ->assertJsonPath('data.final_amount', 230)->assertJsonCount(2, 'data.items')->assertJsonPath('data.items.1.variant_name', 'V')
            ->assertJsonPath('data.paid_at', fn ($v) => $v !== null)->assertJsonPath('data.status_label', 'Confirmed')
            ->assertJsonPath('data.items.0.vat_rate', 21)->assertJsonPath('data.contact.full_name', 'Jan Novak')->assertJsonPath('data.contact.email', 'jan@example.com');

        $this->assertEqualsWithDelta(230 * 21 / 121, $response->json('data.tax_amount'), 0.01);
        $this->assertSame([8, 4, 4], [$p->fresh()->stock_quantity, $v->fresh()->stock_quantity, $q->fresh()->stock_quantity]);
        $this->assertSame(1, $coupon->fresh()->usage_count);
        $this->assertEquals(225, ShopCustomer::where('email', 'jan@example.com')->sole()->total_spent);
        $this->assertShopLog('create', 'Created order: ' . $response->json('data.order_number'));
    }

    /**
     * @description Manual order validation: stock, required fields and every coupon rule; a
     *   fixed coupon; the existing customer is reused.
     * @input P (1 pc): quantity 2; variant V (0 pcs); {}; coupons inactive / future / expired /
     *        exhausted / minimum 1000; fixed 30 EUR coupon for an existing customer.
     * @output 422 "Only 1 pcs …"; 422 variant; 422 fields; 422 per coupon; 201 discount 30, same customer.
     */
    public function test_store_validation_and_coupon_rules(): void
    {
        $this->signIn($this->userWith(['shop-orders-create']));
        $p = $this->product(['name' => 'P', 'stock_quantity' => 1]);
        $v = $this->variant($this->product(['name' => 'Q']), ['variant_name' => 'V', 'stock_quantity' => 0]);
        $line = [['product_id' => $p->id, 'quantity' => 1, 'unit_price' => 100]];

        $this->postJson('/api/shop/orders', $this->payload([['product_id' => $p->id, 'quantity' => 2, 'unit_price' => 100]]))
            ->assertStatus(422)->assertJsonPath('errors', fn ($e) => str_contains($e['items.0.quantity'][0], "Only 1 pcs of product 'P'"));
        $this->postJson('/api/shop/orders', $this->payload([['product_id' => $v->product_id, 'product_variant_id' => $v->id, 'quantity' => 1, 'unit_price' => 1]]))
            ->assertStatus(422)->assertJsonPath('errors', fn ($e) => str_contains($e['items.0.quantity'][0], "variant 'V'"));
        $this->postJson('/api/shop/orders', [])->assertStatus(422)->assertJsonPath('errors.items.0', 'The order must contain at least one item.');
        $this->postJson('/api/shop/orders', $this->payload($line, ['shipping_postal_code' => str_repeat('1', 11)]))->assertStatus(422)->assertJsonValidationErrors(['shipping_postal_code']);

        $cases = [
            'The coupon is invalid or inactive.' => ['is_active' => false],
            'The coupon is not valid yet.' => ['valid_from' => now()->addDay()],
            'The coupon has already expired.' => ['valid_until' => now()->subDay()],
            'The coupon has been exhausted.' => ['max_usage' => 1, 'usage_count' => 1],
            'The minimum order amount is 1,000.00 EUR.' => ['min_order_amount' => 1000],
        ];
        foreach ($cases as $message => $attributes) {
            $coupon = $this->coupon(array_merge(['code' => 'C' . md5($message)], $attributes));
            $this->postJson('/api/shop/orders', $this->payload($line, ['coupon_id' => $coupon->id]))->assertStatus(422)->assertExactJson(['message' => $message]);
        }

        $existing = $this->customer(['email' => 'jan@example.com']);
        $fixed = $this->coupon(['code' => 'FIX30', 'discount_type' => 'fixed', 'discount_value' => 30]);
        $this->postJson('/api/shop/orders', $this->payload($line, ['coupon_id' => $fixed->id]))->assertCreated()
            ->assertJsonPath('data.discount_amount', 30)->assertJsonPath('data.customer_id', $existing->id)->assertJsonPath('data.final_amount', 75);
        $this->assertSame(1, ShopCustomer::count());
    }

    /**
     * @description A database error answers 500 without SQL details and takes nothing from stock.
     * @input shop_orders INSERT fails.
     * @output 500 "Order creation failed."; P stock unchanged; shop log 'error'.
     */
    public function test_store_database_error(): void
    {
        $this->signIn($this->userWith(['shop-orders-create']));
        $p = $this->product(['name' => 'P']);
        $this->failOn('shop_orders', 'INSERT');

        $this->postJson('/api/shop/orders', $this->payload([['product_id' => $p->id, 'quantity' => 1, 'unit_price' => 100]]))
            ->assertStatus(500)->assertExactJson(['message' => 'Order creation failed.']);
        $this->assertSame(10, $p->fresh()->stock_quantity);
        $this->assertShopLog('error', 'Order creation failed');
    }

    /**
     * @description Edit: customer details, own items changed / deleted / added, totals with a
     *   percent coupon and shipping recalculated; items of ANOTHER order are never touched (IDOR);
     *   detail; 404s.
     * @input Order O (coupon 10 %, items i1 P×1, i2 P×1), order X (item x1). PUT O {first_name Iva,
     *        items [{id i1, 3 × 100}, {id x1, 9 × 1}, {new P×1 @50}], delete_items [i2, x1]}; GET; /999.
     * @output 200: order contact Iva (customer master data unchanged: Eva, finding #23); items i1 (300)
     *   + new (50); total 350, discount 35, final 320; x1 unchanged; stock of the pending order moved by
     *   the item edits (finding #24): 10 − 2 (1 → 3) + 1 (deleted) − 1 (new) = 8.
     */
    public function test_update_items_of_own_order_only(): void
    {
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $p = $this->product(['name' => 'P']);
        $coupon = $this->coupon();
        $order = $this->order(null, ['coupon_id' => $coupon->id, 'discount_type' => 'percent', 'discount_value' => 10, 'shipping_method_id' => $this->shipping->id, 'shipping_amount' => 5], [[$p, 1], [$p, 1]]);
        [$i1, $i2] = $order->items()->orderBy('id')->get()->all();
        $foreign = $this->order(null, [], [[$p, 2]]);
        $x1 = $foreign->items()->sole();

        $this->getJson("/api/shop/orders/{$order->id}")->assertOk()->assertJsonCount(2, 'data.items');
        $this->getJson('/api/shop/orders/999')->assertStatus(404);

        $this->putJson("/api/shop/orders/{$order->id}", [
            'first_name' => 'Iva',
            'items' => [
                ['id' => $i1->id, 'product_id' => $p->id, 'quantity' => 3, 'unit_price' => 100],
                ['id' => $x1->id, 'product_id' => $p->id, 'quantity' => 9, 'unit_price' => 1],
                ['product_id' => $p->id, 'quantity' => 1, 'unit_price' => 50],
            ],
            'delete_items' => [$i2->id, $x1->id],
        ])->assertOk()->assertJsonPath('data.contact.first_name', 'Iva')->assertJsonPath('data.customer.first_name', 'Eva')->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.total_amount', 350)->assertJsonPath('data.discount_amount', 35)->assertJsonPath('data.shipping_amount', 5)->assertJsonPath('data.final_amount', 320);

        $this->assertSame([2, '242.00'], [$x1->fresh()->quantity, $x1->fresh()->total_price]);
        $this->assertNull(ShopOrderItem::find($i2->id));
        $this->assertSame(8, $p->fresh()->stock_quantity);
        $this->assertSame('Iva', $order->fresh()->customer_first_name);
        $this->assertShopLog('update', 'Updated order: ' . $order->order_number);
        $this->putJson('/api/shop/orders/999', ['notes' => 'x'])->assertStatus(404);
    }

    /**
     * @description Cancelling returns the pieces to stock, reopening takes them again, a
     *   status change between active states moves nothing; a fixed coupon in the totals.
     * @input Order (fixed 20 EUR coupon, no shipping) with P×2 (P stock 8) and V×1 (V stock 4);
     *        PUT status canceled; PUT status pending; PUT status shipped.
     * @output P 10 / V 5 after cancel; P 8 / V 4 after reopen; unchanged after shipped; discount 20.
     */
    public function test_update_status_moves_stock(): void
    {
        $this->signIn($this->userWith(['shop-orders-update']));
        $p = $this->product(['name' => 'P', 'stock_quantity' => 8]);
        $q = $this->product(['name' => 'Q']);
        $v = $this->variant($q, ['stock_quantity' => 4]);
        $fixed = $this->coupon(['code' => 'FIX20', 'discount_type' => 'fixed', 'discount_value' => 20]);
        $order = $this->order(null, ['coupon_id' => $fixed->id, 'discount_amount' => 20], [[$p, 2], [$q, 1, $v]]);

        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'canceled', 'unusual_confirmed' => true])->assertOk()->assertJsonPath('data.status', 'canceled')->assertJsonPath('data.discount_amount', 20);
        $this->assertSame([10, 5, 5], [$p->fresh()->stock_quantity, $v->fresh()->stock_quantity, $q->fresh()->stock_quantity]);
        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'pending', 'unusual_confirmed' => true])->assertOk();
        $this->assertSame([8, 4], [$p->fresh()->stock_quantity, $v->fresh()->stock_quantity]);
        $this->putJson("/api/shop/orders/{$order->id}", ['unusual_confirmed' => true, 'status' => 'shipped', 'shipped_at' => '2026-10-23 10:00:00'])->assertOk()->assertJsonPath('data.shipped_at', fn ($t) => str_starts_with($t, '2026-10-23'));
        $this->assertSame([8, 4], [$p->fresh()->stock_quantity, $v->fresh()->stock_quantity]);
        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'lost'])->assertStatus(422);
    }

    /**
     * @description Edit rules: a newly assigned coupon must be valid (the current one may stay);
     *   a database error answers 500 without SQL details.
     * @input Order with expired coupon E: PUT {coupon_id E}; PUT {coupon_id other expired};
     *        failing shop_orders UPDATE.
     * @output 200; 422 "no longer valid"; 500 "Update failed.".
     */
    public function test_update_rules_and_error(): void
    {
        $this->signIn($this->userWith(['shop-orders-update']));
        $expired = $this->coupon(['code' => 'OLD', 'valid_until' => now()->subDay()]);
        $other = $this->coupon(['code' => 'OLD2', 'valid_until' => now()->subDay()]);
        $order = $this->order(null, ['coupon_id' => $expired->id], [[$this->product(), 1]]);

        $this->putJson("/api/shop/orders/{$order->id}", ['coupon_id' => $expired->id])->assertOk();
        $this->putJson("/api/shop/orders/{$order->id}", ['coupon_id' => $other->id])->assertStatus(422)
            ->assertJsonPath('errors.coupon_id.0', 'This coupon is no longer valid and cannot be newly assigned to the order.');

        $this->failOn('shop_orders', 'UPDATE');
        $this->putJson("/api/shop/orders/{$order->id}", ['notes' => 'Boom'])->assertStatus(500)->assertExactJson(['message' => 'Update failed.']);
    }

    /**
     * @description Delete: an order that has not left yet gives its pieces back once - already by the trash (W-12), not
     *   again by the permanent delete, nothing for a cancelled one; restore takes them again, or is refused when
     *   they were sold meanwhile; empty trash; 404s; database errors.
     * @input P stock 5. A (P×2, pending), B (P×1, canceled), C (P×3, pending, trashed), D.
     * @output A soft: P 7; A permanent: P 7; B permanent: P 7; D deleted 8, not restored with 0 pcs (422, still in the trash),
     *   restored 7; trash: P 10; 404s; 500s.
     */
    public function test_delete_restore_and_trash(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $p = $this->product(['name' => 'P', 'stock_quantity' => 5]);
        $a = $this->order(null, [], [[$p, 2]]);
        $b = $this->order(null, ['status' => 'canceled'], [[$p, 1]]);
        $c = $this->order(null, [], [[$p, 3]]);
        $d = $this->order(null, [], [[$p, 1]]);

        $this->deleteJson("/api/shop/orders/{$a->id}")->assertNoContent();
        $this->assertSoftDeleted($a);
        $this->assertSame(7, $p->fresh()->stock_quantity);
        $this->permanently("/api/shop/orders/{$a->id}?force_delete=1")->assertNoContent();
        $this->assertSame(7, $p->fresh()->stock_quantity);
        $this->assertSame(0, ShopOrderItem::where('order_id', $a->id)->count());
        $this->permanently("/api/shop/orders/{$b->id}?force_delete=1")->assertNoContent();
        $this->assertSame(7, $p->fresh()->stock_quantity);
        $this->assertShopLog('hard_delete', "Deleted order ID: {$b->id}");
        $this->deleteJson('/api/shop/orders/999')->assertStatus(404);

        $this->deleteJson("/api/shop/orders/{$d->id}")->assertNoContent();
        $p->update(['stock_quantity' => 0]);
        $this->postJson("/api/shop/orders/{$d->id}/restore")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_OUT_OF_STOCK');
        $this->assertSoftDeleted($d);
        $p->update(['stock_quantity' => 8]);
        $this->postJson("/api/shop/orders/{$d->id}/restore")->assertOk()->assertJsonPath('data.deleted_at', null)->assertJsonCount(1, 'data.items');
        $this->assertSame(7, $p->fresh()->stock_quantity);
        $this->assertShopLog('restore', "Restored order ID: {$d->id}");
        $this->postJson('/api/shop/orders/999/restore')->assertStatus(404);

        $c->delete();
        $this->permanently('/api/shop/orders/force-delete-all')->assertNoContent();
        $this->assertSame(10, $p->fresh()->stock_quantity);
        $this->assertNull(ShopOrder::withTrashed()->find($c->id));
        $this->assertShopLog('force_delete_all', 'Count: 1');

        $e = $this->order(null, [], [[$p, 1]]);
        $e->delete();
        $this->failOn('shop_orders', 'DELETE');
        $this->permanently("/api/shop/orders/{$d->id}?force_delete=1")->assertStatus(500)->assertJson(['message' => 'Deletion failed.']);
        $this->permanently('/api/shop/orders/force-delete-all')->assertStatus(500)->assertJson(['message' => 'Error purging trash.']);
        $this->assertSame(10, $p->fresh()->stock_quantity);
        $this->failOn('shop_orders', 'UPDATE');
        $this->postJson("/api/shop/orders/{$e->id}/restore")->assertStatus(500)->assertJson(['message' => 'Order restoration failed.']);
    }

    /**
     * @description EU VAT (finding #21): the rate of every line is stored from the catalogue
     *   (variant price, else product price; the form value only without catalogue price) and the
     *   order tax uses the stored rates - also after an edit.
     * @input Product R price 110 EUR at 10 % (form sends 21 %), variant Z of another product with own price at 0 %,
     *        product N without price (form 12 %); PUT adding another R line.
     * @output Items vat 10 / 0 / 12 stored; tax = 2×110×10/110 + 0 + 50×12/112, each with its share of the shipping; after the edit the
     *   new line has 10 % and the tax is recomputed with the stored rates (not 21 %).
     */
    public function test_vat_rate_is_stored_per_item(): void
    {
        $this->signIn($this->userWith(['shop-orders-create', 'shop-orders-update']));
        $reduced = $this->product(['name' => 'R'], ['vat_rate' => 10, 'price_eur_with_vat' => 110, 'price_eur_without_vat' => 100]);
        $zero = $this->variant($this->product(['name' => 'Zero']), ['variant_name' => 'Z'], ['vat_rate' => 0, 'price_eur_with_vat' => 30, 'price_eur_without_vat' => 30]);
        $noPrice = $this->product(['name' => 'N'], null);

        $response = $this->postJson('/api/shop/orders', $this->payload([
            ['product_id' => $reduced->id, 'quantity' => 2, 'unit_price' => 110, 'vat_rate' => 21],
            ['product_id' => $zero->product_id, 'product_variant_id' => $zero->id, 'quantity' => 1, 'unit_price' => 30, 'vat_rate' => 21],
            ['product_id' => $noPrice->id, 'quantity' => 1, 'unit_price' => 50, 'vat_rate' => 12],
        ]))->assertCreated();

        $this->assertSame([10.0, 0.0, 12.0], array_map('floatval', array_column($response->json('data.items'), 'vat_rate')));
        $this->assertEquals([10, 0, 12], ShopOrderItem::orderBy('id')->pluck('vat_rate')->map(fn ($v) => (float) $v)->all());
        // The shipping (5) is split by the goods: 220 : 50 : 30 of 300.
        $this->assertEqualsWithDelta(223.67 * 10 / 110 + 50.83 * 12 / 112, $response->json('data.tax_amount'), 0.011);

        $id = $response->json('data.id');
        $items = collect($response->json('data.items'))->map(fn ($i) => ['id' => $i['id'], 'product_id' => $i['product_id'], 'product_variant_id' => $i['product_variant_id'], 'quantity' => $i['quantity'], 'unit_price' => $i['unit_price']])->all();
        $items[] = ['product_id' => $reduced->id, 'quantity' => 1, 'unit_price' => 110];
        $edited = $this->putJson("/api/shop/orders/{$id}", ['items' => $items])->assertOk();

        $this->assertEquals(10, $edited->json('data.items.3.vat_rate'));
        $this->assertEqualsWithDelta(334.02 * 10 / 110 + 50.61 * 12 / 112, $edited->json('data.tax_amount'), 0.011);
    }

    /**
     * @description Item edits move stock only while the order holds it (finding #24): a cancelled
     *   order's items can be changed without touching the stock; reopening then takes the edited
     *   quantities; a variant line moves the variant (and the product sum).
     * @input Cancelled order with P×1 (P 10) and V×1 (V 5); PUT P→4, V→2; PUT status pending; PUT V→1.
     * @output Stock unchanged after the first edit; P 6 / V 3 after reopen; V 4 after lowering V to 1.
     */
    public function test_item_edits_move_stock_only_for_active_orders(): void
    {
        $this->signIn($this->userWith(['shop-orders-update']));
        $p = $this->product(['name' => 'P']);
        $q = $this->product(['name' => 'Q']);
        $v = $this->variant($q, ['variant_name' => 'V', 'stock_quantity' => 5]);
        $order = $this->order(null, ['status' => 'canceled'], [[$p, 1], [$q, 1, $v]]);
        [$ip, $iv] = $order->items()->orderBy('id')->get()->all();
        $line = fn ($item, $product, $qty, $variant = null) => array_filter(['id' => $item->id, 'product_id' => $product->id, 'product_variant_id' => $variant?->id, 'quantity' => $qty, 'unit_price' => 10]);

        $this->putJson("/api/shop/orders/{$order->id}", ['items' => [$line($ip, $p, 4), $line($iv, $q, 2, $v)]])->assertOk();
        $this->assertSame([10, 5], [$p->fresh()->stock_quantity, $v->fresh()->stock_quantity]);

        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'pending', 'unusual_confirmed' => true])->assertOk();
        $this->assertSame([6, 3, 3], [$p->fresh()->stock_quantity, $v->fresh()->stock_quantity, $q->fresh()->stock_quantity]);

        $this->putJson("/api/shop/orders/{$order->id}", ['items' => [$line($iv, $q, 1, $v)]])->assertOk();
        $this->assertSame([4, 4], [$v->fresh()->stock_quantity, $q->fresh()->stock_quantity]);
    }

    /**
     * @description The agreed price of an order holds (shop audit 2026-12-24, O-01, O-02): saving it
     *   unchanged - what the form always does - changes nothing, although the shipping costs more, the
     *   coupon has another value and is used up; changed goods keep the discount rule and the
     *   shipping price of the sale; only another shipping method brings its price of today.
     * @input Order P×2 at 100 (200), coupon 10 % (max 1 use, used), shipping 5, stored rule; then shipping 5 → 9,
     *   coupon → 50 %; PUT the same data + status confirmed; PUT quantity 3; the coupon deleted, PUT
     *   quantity 1; PUT shipping method Courier (7).
     * @output 185; 185 (all amounts the same); 300 − 30 + 5 = 275; 100 − 10 + 5 = 95; 100 − 10 + 7 = 97.
     */
    public function test_price_of_an_existing_order_holds(): void
    {
        $this->signIn($this->userWith(['shop-orders-create', 'shop-orders-update']));
        $p = $this->product(['name' => 'P']);
        $coupon = $this->coupon(['max_usage' => 1]);
        $created = $this->postJson('/api/shop/orders', $this->payload([['product_id' => $p->id, 'quantity' => 2, 'unit_price' => 100]], ['coupon_id' => $coupon->id]))
            ->assertCreated()->assertJsonPath('data.final_amount', 185)->json('data');

        $this->shipping->update(['base_price' => 9]);
        $coupon->fresh()->update(['discount_value' => 50]);
        $line = fn (int $quantity) => ['items' => [['id' => $created['items'][0]['id'], 'product_id' => $p->id, 'quantity' => $quantity, 'unit_price' => 100]]];
        $same = ['coupon_id' => $coupon->id, 'shipping_method_id' => $this->shipping->id] + $line(2);

        $url = "/api/shop/orders/{$created['id']}";
        $saved = $this->putJson($url, ['status' => 'confirmed'] + $same)->assertOk()->assertJsonPath('data.status', 'confirmed')->json('data');
        foreach (['total_amount', 'discount_amount', 'tax_amount', 'shipping_amount', 'final_amount'] as $amount) {
            $this->assertSame($created[$amount], $saved[$amount], $amount);
        }

        $this->putJson($url, $line(3) + $same)->assertOk()->assertJsonPath('data.discount_amount', 30)->assertJsonPath('data.shipping_amount', 5)->assertJsonPath('data.final_amount', 275);
        $coupon->fresh()->forceDelete();
        $this->putJson($url, $line(1))->assertOk()->assertJsonPath('data.coupon_id', null)->assertJsonPath('data.discount_amount', 10)->assertJsonPath('data.final_amount', 95);
        $courier = $this->shippingMethod(['code' => 'courier', 'base_price' => 7]);
        $this->putJson($url, ['shipping_method_id' => $courier->id])->assertOk()->assertJsonPath('data.shipping_amount', 7)->assertJsonPath('data.final_amount', 97);
    }

    /**
     * @description An order from before the stored rule: its coupon counts only while it still gives
     *   the stored discount, otherwise the stored amount stays; a removed coupon removes the discount.
     * @input Order 200 EUR with coupon 10 % and discount 20 (no rule); quantity → 3; the coupon → 50 %,
     *   quantity → 4; quantity so that the goods cost 10; coupon removed.
     * @output discount 30; 30 (kept); 10 (at most the goods); 0.
     */
    public function test_discount_of_an_order_without_the_stored_rule(): void
    {
        $this->signIn($this->userWith(['shop-orders-update']));
        $p = $this->product(['name' => 'P', 'stock_quantity' => 50]);
        $coupon = $this->coupon();
        $order = $this->order(null, ['coupon_id' => $coupon->id, 'total_amount' => 200, 'discount_amount' => 20], [[$p, 2]]);
        $item = $order->items()->sole();
        $item->update(['unit_price' => 100, 'total_price' => 200]);
        $put = fn (int $quantity, float $price, array $more = []) => $this->putJson("/api/shop/orders/{$order->id}",
            ['items' => [['id' => $item->id, 'product_id' => $p->id, 'quantity' => $quantity, 'unit_price' => $price]]] + $more)->assertOk();

        $put(3, 100)->assertJsonPath('data.discount_amount', 30);
        $coupon->update(['discount_value' => 50]);
        $put(4, 100)->assertJsonPath('data.discount_amount', 30);
        $put(1, 10)->assertJsonPath('data.discount_amount', 10)->assertJsonPath('data.tax_amount', 0);
        $put(1, 10, ['coupon_id' => null])->assertJsonPath('data.discount_amount', 0);
    }

    /**
     * @description The stock never goes below zero (shop audit 2026-12-24, W-04): more pieces on a
     *   line, a new line, lines that are too many only together and reopening a cancelled order are
     *   refused with the available quantity and nothing is changed; an order entered as cancelled
     *   takes nothing.
     * @input P 3 pcs: order P×1; PUT ×9; PUT + new line ×9; cancelled order P×5 → pending; new order
     *   with lines 2 + 2; new cancelled order ×1.
     * @output 422 SHOP_OUT_OF_STOCK (item P, available 3) every time, quantity / status / stock unchanged; 201 and stock 3.
     */
    public function test_stock_never_goes_below_zero(): void
    {
        $this->signIn($this->userWith(['shop-orders-create', 'shop-orders-update']));
        $p = $this->product(['name' => 'P', 'stock_quantity' => 3]);
        $order = $this->order(null, [], [[$p, 1]]);
        $item = $order->items()->sole();
        $canceled = $this->order(null, ['status' => 'canceled'], [[$p, 5]]);
        $new = ['product_id' => $p->id, 'quantity' => 9, 'unit_price' => 1];
        $refused = fn ($response) => $response->assertStatus(422)->assertJsonPath('error_code', 'SHOP_OUT_OF_STOCK')->assertJsonPath('item', 'P')->assertJsonPath('available', 3);

        $refused($this->putJson("/api/shop/orders/{$order->id}", ['notes' => 'x', 'items' => [['id' => $item->id] + $new]]));
        $refused($this->putJson("/api/shop/orders/{$order->id}", ['items' => [$new]]));
        $refused($this->putJson("/api/shop/orders/{$canceled->id}", ['status' => 'pending', 'unusual_confirmed' => true]));
        $this->assertSame([1, null, 1, 'canceled'], [$item->fresh()->quantity, $order->fresh()->notes, $order->items()->count(), $canceled->fresh()->status]);
        $this->postJson('/api/shop/orders', $this->payload([['quantity' => 2] + $new, ['quantity' => 2] + $new]))->assertStatus(422)->assertJsonPath('available', 1);
        $this->assertSame([3, 2], [$p->fresh()->stock_quantity, ShopOrder::count()]);

        $this->postJson('/api/shop/orders', $this->payload([['quantity' => 1] + $new], ['status' => 'canceled']))->assertCreated();
        $this->assertSame(3, $p->fresh()->stock_quantity);
    }

    /**
     * @description A new line is a product without variants, or a variant of its product - never a
     *   variant of another product or a product with variants as a whole; a stored line without a
     *   variant stays editable after the product got variants.
     * @input A without variants, B with variant V; lines A, A + V, B, B + V; stored line B without variant.
     * @output 201; 422; 422; 201; 200.
     */
    public function test_variant_belongs_to_its_product(): void
    {
        $this->signIn($this->userWith(['shop-orders-create', 'shop-orders-update']));
        $a = $this->product(['name' => 'A']);
        $b = $this->product(['name' => 'B']);
        $stored = $this->order(null, [], [[$b, 1]]);
        $v = $this->variant($b);
        $post = fn ($product, $variant) => $this->postJson('/api/shop/orders', $this->payload([['product_id' => $product->id, 'product_variant_id' => $variant?->id, 'quantity' => 1, 'unit_price' => 10]]));

        $post($a, null)->assertCreated();
        $post($a, $v)->assertStatus(422)->assertJsonValidationErrors(['items.0.product_variant_id']);
        $post($b, null)->assertStatus(422)->assertJsonValidationErrors(['items.0.product_variant_id']);
        $post($b, $v)->assertCreated();
        $this->putJson("/api/shop/orders/{$stored->id}", ['items' => [['id' => $stored->items()->sole()->id, 'product_id' => $b->id, 'quantity' => 1, 'unit_price' => 5]]])->assertOk();
    }

    /**
     * @description Goods that were sent come back only by receiving them (W-07): the state alone moves nothing; good
     *   pieces go to the stock, damaged ones are written off, never more than the customer has.
     * @input P 10 pcs, shipped order P×3 with a note: PUT returned; return 1 good + 1 damaged; 2 more; foreign line; nothing;
     *   PUT 1 pc; the last one good with set_returned; return of a pending order; without the permission.
     * @output 10; 11, movements +2 return −1 damage with the note; 422 ×4; 12, status returned, remaining 0; 422; 403.
     */
    public function test_receives_a_return(): void
    {
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $p = $this->product(['name' => 'P', 'stock_quantity' => 10]);
        $order = $this->order(null, ['status' => 'shipped'], [[$p, 3]]);
        $line = $order->items()->sole()->id;
        $return = fn (int $restock, int $discard, array $more = [], ?int $id = null, ?int $orderId = null) => $this->postJson('/api/shop/orders/' . ($orderId ?? $order->id) . '/return',
            ['items' => [['id' => $id ?? $line, 'restock' => $restock, 'discard' => $discard]]] + $more);

        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'canceled', 'unusual_confirmed' => true])->assertOk();
        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'delivered', 'unusual_confirmed' => true])->assertOk();
        $this->assertSame(10, $p->fresh()->stock_quantity);

        $return(1, 1, ['note' => 'Scratched'])->assertOk()->assertJsonPath('data.items.0.restocked_quantity', 1)->assertJsonPath('data.items.0.discarded_quantity', 1)->assertJsonPath('data.status', 'delivered');
        $this->assertSame(11, $p->fresh()->stock_quantity);
        $this->assertSame([['return', 2, 'Scratched'], ['damage', -1, 'Scratched']], ShopStockMovement::orderBy('id')->get()->map(fn ($m) => [$m->reason, $m->pieces, $m->note])->all());
        $this->assertShopLog('update', '1 pcs to the stock, 1 pcs written off');
        $return(2, 0)->assertStatus(422);
        $return(1, 0, [], 999)->assertStatus(422);
        $return(0, 0)->assertStatus(422);
        // The two pieces that came back can be taken off the line, the one the customer has cannot; the stock stays as it is.
        $lower = fn (int $quantity) => $this->putJson("/api/shop/orders/{$order->id}", ['items' => [['id' => $line, 'product_id' => $p->id, 'quantity' => $quantity, 'unit_price' => 121]], 'unusual_confirmed' => true]);
        $lower(1)->assertOk();
        $this->assertSame([11, 1], [$p->fresh()->stock_quantity, $order->items()->sole()->heldQuantity()]);
        $this->putJson("/api/shop/orders/{$order->id}", ['delete_items' => [$line], 'unusual_confirmed' => true])->assertStatus(422);

        $return(1, 0, ['set_returned' => true])->assertOk()->assertJsonPath('data.status', 'returned');
        $this->assertSame([12, 0], [$p->fresh()->stock_quantity, $order->items()->sole()->heldQuantity()]);

        $pending = $this->order(null, [], [[$p, 1]]);
        $return(1, 0, [], $pending->items()->sole()->id, $pending->id)->assertStatus(422);
        $this->signIn($this->userWith(['shop-orders-view']));
        $return(1, 0)->assertStatus(403);
    }

    /**
     * @description Opening an order again takes exactly the pieces that came back: a canceled one all of them, after a
     *   partial return none when the state only changes to delivered, all when the order is to be sent again.
     * @input P 10 pcs; pending order P×2: canceled, 3 pcs instead, opened; shipped order P×2: 1 pc back, returned, delivered, processing.
     * @output 12, 12, 9; 10, 10, 10, 9.
     */
    public function test_opening_an_order_again(): void
    {
        $this->signIn($this->userWith(['shop-orders-update']));
        $p = $this->product(['name' => 'P', 'stock_quantity' => 10]);
        $put = function (ShopOrder $order, array $body) use ($p) {
            $this->putJson("/api/shop/orders/{$order->id}", $body + ['unusual_confirmed' => true])->assertOk();

            return $p->fresh()->stock_quantity;
        };
        $order = $this->order(null, [], [[$p, 2]]);
        $lines = ['items' => [['id' => $order->items()->sole()->id, 'product_id' => $p->id, 'quantity' => 3, 'unit_price' => 121]]];
        $this->assertSame([12, 12, 9], [$put($order, ['status' => 'canceled']), $put($order, $lines), $put($order, ['status' => 'pending', 'unusual_confirmed' => true])]);

        $sent = $this->order(null, ['status' => 'shipped'], [[$p, 2]]);
        $this->postJson("/api/shop/orders/{$sent->id}/return", ['items' => [['id' => $sent->items()->sole()->id, 'restock' => 1, 'discard' => 0]]])->assertOk();
        $this->assertSame(10, $p->fresh()->stock_quantity);
        $this->assertSame([10, 10, 9], [$put($sent, ['status' => 'returned']), $put($sent, ['status' => 'delivered']), $put($sent, ['status' => 'processing'])]);
    }

    /**
     * @description A canceled order gives the use of its coupon back, opening it takes it again (O-15); another coupon moves
     *   the use; a new order entered as canceled uses none.
     * @input Coupons A (used once by the order), B: PUT canceled, pending, coupon B; POST canceled with B.
     * @output A 0, 1, 0; B 1, still 1.
     */
    public function test_coupon_use_follows_the_order(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $a = $this->coupon(['code' => 'A', 'usage_count' => 1]);
        $b = $this->coupon(['code' => 'B']);
        $p = $this->product(['name' => 'P']);
        $order = $this->order(null, ['coupon_id' => $a->id], [[$p, 1]]);
        $put = fn (array $body) => $this->putJson("/api/shop/orders/{$order->id}", $body + ['unusual_confirmed' => true])->assertOk();
        $uses = fn () => [(int) $a->fresh()->usage_count, (int) $b->fresh()->usage_count];
        $put(['status' => 'canceled']);
        $this->assertSame([0, 0], $uses());
        $put(['status' => 'pending', 'unusual_confirmed' => true]);
        $this->assertSame([1, 0], $uses());
        $put(['coupon_id' => $b->id]);
        $this->assertSame([0, 1], $uses());
        $this->postJson('/api/shop/orders', $this->payload([['product_id' => $p->id, 'quantity' => 1, 'unit_price' => 100]], ['status' => 'canceled', 'coupon_id' => $b->id]))->assertCreated();
        $this->assertSame([0, 1], $uses());
    }

    /**
     * @description The order keeps the buyer contact given for it (snapshot): an existing customer
     *   is only linked (master data untouched, also a trashed one), the search finds the snapshot
     *   e-mail, and an order without snapshot shows the customer's data.
     * @input Trashed customer jan@example.com 'Old'; admin order for jan@example.com as Jan Novak;
     *        order without snapshot of customer Eva; search 'jan@example'.
     * @output Same customer id, still trashed, first_name Old; contact Jan Novak; Eva's order contact
     *   from the customer; search finds the new order.
     */
    public function test_order_keeps_its_contact(): void
    {
        $this->signIn($this->userWith(['shop-orders-create', 'shop-orders-view']));
        $p = $this->product(['name' => 'P']);
        $old = $this->customer(['email' => 'jan@example.com', 'first_name' => 'Old']);
        $old->delete();

        $response = $this->postJson('/api/shop/orders', $this->payload([['product_id' => $p->id, 'quantity' => 1, 'unit_price' => 100]]))
            ->assertCreated()->assertJsonPath('data.customer_id', $old->id)->assertJsonPath('data.contact.full_name', 'Jan Novak');
        $this->assertTrue($old->fresh()->trashed());
        $this->assertSame('Old', $old->fresh()->first_name);

        $legacy = $this->order($this->customer());
        $this->getJson("/api/shop/orders/{$legacy->id}")->assertJsonPath('data.contact.full_name', 'Eva Nova')->assertJsonPath('data.contact.email', 'eva@example.com');
        $this->assertSame([$response->json('data.id')], array_column($this->getJson('/api/shop/orders?search=jan@example')->json('data'), 'id'));
    }

    /**
     * @description The price shown in the order form (POST orders/quote) is the price saving it gives, and nothing
     *   is stored: an existing order keeps its agreed shipping, fee and discount rule, another method brings
     *   its own price, a coupon newly chosen is checked.
     * @input Order 2 × 100 EUR with SAVE10, shipping 5, COD fee 2; prices of the methods raised; the quote as stored, with 3
     *   pieces, with another payment; a new order with a coupon of the minimum 1000; without a permission; unknown order.
     * @output stored amounts; the same as after the PUT; fee 0; coupon_problem min_amount and no discount; 403; 404.
     */
    public function test_quote_of_an_edited_order(): void
    {
        $this->signIn($this->userWith(['shop-orders-create', 'shop-orders-update', 'shop-orders-view']));
        $p = $this->product(['name' => 'P', 'stock_quantity' => 20]);
        $shipping = $this->shippingMethod(['code' => 'cod', 'allows_cod' => true, 'cod_price' => 2]);
        $cod = $this->paymentMethod(['code' => 'cash_on_delivery']);
        $transfer = $this->paymentMethod(['code' => 'bank_transfer_cz']);
        $body = ['shipping_method_id' => $shipping->id, 'payment_method_id' => $cod->id, 'coupon_id' => $this->coupon()->id];
        $order = $this->postJson('/api/shop/orders', $this->payload([['product_id' => $p->id, 'quantity' => 2, 'unit_price' => 100]], $body))->assertCreated()->json('data');
        $this->assertEquals([200, 20, 5, 2, 187], [$order['total_amount'], $order['discount_amount'], $order['shipping_amount'], $order['payment_fee'], $order['final_amount']]);
        $shipping->update(['base_price' => 50, 'cod_price' => 50]);

        $line = fn (int $quantity) => [['id' => $order['items'][0]['id'], 'product_id' => $p->id, 'quantity' => $quantity, 'unit_price' => 100]];
        $quote = fn (array $change) => $this->postJson('/api/shop/orders/quote', $change + ['order_id' => $order['id']] + $body)->assertOk()->json('data');
        $this->assertEquals($order['final_amount'], $quote(['items' => $line(2)])['totals']['final_amount']);
        $three = $quote(['items' => $line(3)]);
        $this->assertEquals([300, 30, 5, 2, 277], [$three['totals']['total_amount'], $three['totals']['discount_amount'], $three['totals']['shipping_amount'], $three['totals']['payment_fee'], $three['totals']['final_amount']]);
        $this->assertSame(2, ShopOrderItem::sole()->quantity);
        $saved = $this->putJson("/api/shop/orders/{$order['id']}", ['items' => $line(3)])->assertOk()->json('data');
        $this->assertEquals([$three['totals']['final_amount'], $three['totals']['tax_amount'], $three['vat']], [$saved['final_amount'], $saved['tax_amount'], $saved['vat']]);
        $this->assertEquals([5, 0], array_values(array_intersect_key($quote(['items' => $line(3), 'payment_method_id' => $transfer->id])['totals'], ['shipping_amount' => 1, 'payment_fee' => 1])));

        $new = $quote(['order_id' => null, 'coupon_id' => $this->coupon(['code' => 'BIG', 'min_order_amount' => 1000])->id, 'items' => [['product_id' => $p->id, 'quantity' => 1, 'unit_price' => 100]]]);
        $this->assertEquals(['reason' => 'min_amount', 'min_order_amount' => 1000], $new['coupon_problem']);
        $this->assertEquals([0, 50, 50, 200], [$new['totals']['discount_amount'], $new['totals']['shipping_amount'], $new['totals']['payment_fee'], $new['totals']['final_amount']]);
        $this->postJson('/api/shop/orders/quote', ['order_id' => 999, 'items' => []])->assertStatus(404);
        $this->signIn($this->user());
        $this->postJson('/api/shop/orders/quote', ['items' => []])->assertStatus(403);
    }

    /**
     * @description The address and the phone of an order written by the admin: a pickup in the shop needs no address, a delivery does - also when
     *   the order is changed to it; an older phone stays until somebody changes it.
     * @input New order with a pickup and no address; changed to a delivery without and with an address; an old phone '12 34' sent back, then
     *   'abc' and '0901 234 567' for Slovakia.
     * @output 201; 422; 200; 200, 422, '+421901234567'; a part of the billing address 422, the whole one stored and erased again.
     */
    public function test_address_and_phone(): void
    {
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-create', 'shop-orders-update']));
        $pickup = $this->shippingMethod(['code' => 'store', 'shipping_type' => 'store']);
        $none = ['shipping_address' => '', 'shipping_city' => '', 'shipping_postal_code' => '', 'shipping_country' => ''];
        $items = [['product_id' => $this->product()->id, 'quantity' => 1, 'unit_price' => 121]];

        $this->postJson('/api/shop/orders', $this->payload($items, $none))->assertStatus(422)->assertJsonValidationErrors(['shipping_address']);
        $id = $this->postJson('/api/shop/orders', $this->payload($items, $none + ['shipping_method_id' => $pickup->id]))->assertCreated()
            ->assertJsonPath('data.shipping_address', null)->assertJsonPath('data.contact.phone', '+420777111222')->json('data.id');
        $put = fn (array $data) => $this->putJson("/api/shop/orders/{$id}", $data);
        $put(['shipping_method_id' => $this->shipping->id])->assertStatus(422)->assertJsonValidationErrors(['shipping_address']);
        $put(['shipping_method_id' => $this->shipping->id, 'shipping_address' => 'Main 1', 'shipping_city' => 'Žilina', 'shipping_postal_code' => '01001', 'shipping_country' => 'SK'])->assertOk();

        ShopOrder::whereKey($id)->toBase()->update(['customer_phone' => '12 34']);
        $put(['phone' => '12 34'])->assertOk()->assertJsonPath('data.contact.phone', '12 34');
        $put(['phone' => 'abc'])->assertStatus(422)->assertJsonValidationErrors(['phone']);
        $put(['phone' => '0901 234 567'])->assertOk()->assertJsonPath('data.contact.phone', '+421901234567');

        // Address of the document: the whole one, or none.
        $billing = ['billing_address' => 'Dlouhá 5', 'billing_city' => 'Brno', 'billing_postal_code' => '60200', 'billing_country' => 'CZ'];
        $put(['billing_address' => 'Dlouhá 5'])->assertStatus(422)->assertJsonValidationErrors(['billing_city', 'billing_country']);
        $put($billing)->assertOk()->assertJsonPath('data.billing_city', 'Brno')->assertJsonPath('data.shipping_city', 'Žilina');
        $put(array_fill_keys(array_keys($billing), null))->assertOk()->assertJsonPath('data.billing_address', null);
        $this->postJson('/api/shop/orders', $this->payload($items, $billing + ['email' => 'second@example.com']))->assertCreated()->assertJsonPath('data.billing_address', 'Dlouhá 5');
    }

    /**
     * @description An order entered by the admin follows the rules of the checkout: the limits of a coupon, one customer whatever the letter case of the
     *   e-mail; the customer gets the confirmation only when it is ticked.
     * @input Coupon once per customer and twice in total: JAN@, jan@ again, eva@, ota@; send_confirmation at the first one.
     * @output 201 with jan@ and one e-mail; 422 already used; 201; 422 exhausted; 2 uses, 2 orders.
     */
    public function test_admin_order_follows_the_checkout(): void
    {
        Mail::fake();
        $this->signIn($this->userWith(self::ALL));
        $items = [['product_id' => $this->product()->id, 'quantity' => 1, 'unit_price' => 121]];
        $coupon = $this->coupon(['max_usage' => 2, 'max_usage_per_customer' => 1]);
        $post = fn (string $email, array $data = []) => $this->postJson('/api/shop/orders', $this->payload($items, ['email' => $email, 'coupon_id' => $coupon->id] + $data));

        $post('JAN@example.com', ['send_confirmation' => true])->assertCreated()->assertJsonPath('data.contact.email', 'jan@example.com');
        $post('jan@example.com')->assertStatus(422)->assertJsonPath('message', 'The customer has already used the coupon.');
        $post('eva@example.com')->assertCreated();
        $post('ota@example.com')->assertStatus(422)->assertJsonPath('message', 'The coupon has been exhausted.');
        $this->assertSame([2, 2], [$coupon->fresh()->usage_count, ShopOrder::count()]);
        Mail::assertQueued(ShopOrderConfirmation::class, 1);
        $this->assertStringContainsString('Novak', (new ShopOrderConfirmation(ShopOrder::orderBy('id')->first()))->render());
    }

    /**
     * @description The form of an order gets its choices with the permission for the orders alone, without the settings of the payments.
     * @input A product with a variant, an order person without other permissions; the goods searched for by '', 'big mug', 'BIG', 'big lamp'; a user without any.
     * @output goods with prices, methods and coupons, no bank account or gateway settings; 403.
     */
    public function test_form_options(): void
    {
        $product = $this->product(['name' => 'Mug']);
        $this->variant($product, ['variant_name' => 'Big'], ['price_eur_with_vat' => 60.5]);
        $this->coupon();
        $this->signIn($this->userWith(['shop-orders-view']));
        $data = $this->getJson('/api/shop/orders/form-options')->assertOk()->json('data');
        $goods = fn (string $text) => $this->getJson('/api/shop/orders/goods?search=' . urlencode($text))->assertOk()->json('data');
        $this->assertSame(['Mug', 'Big'], [$goods('')[0]['name'], $goods('')[0]['variants'][0]['variant_name']]);
        $this->assertEquals([121, 60.5], [$goods('big mug')[0]['prices']['price_eur_with_vat'], $goods('BIG')[0]['variants'][0]['prices']['price_eur_with_vat']]);
        $this->assertSame([], $goods('big lamp'));
        $this->assertSame(['id', 'code', 'name', 'is_active'], array_keys($data['payment_methods'][0]));
        $this->assertSame([$this->shipping->id, 'SAVE10'], [$data['shipping_methods'][0]['id'], $data['coupons'][0]['code']]);
        $this->signIn($this->user());
        $this->getJson('/api/shop/orders/form-options')->assertForbidden();
        $this->getJson('/api/shop/orders/goods')->assertForbidden();
    }

    /**
     * @description The search knows what a calling customer has at hand.
     * @input Order of Eva Nová, +420777123456, with a "Red mug", a parcel DR-55 and another number at the order; another order. Searched: the name in another
     *   order, the phone with spaces, both numbers, the goods, a part of the address, words of two orders.
     * @output The order every time, nothing for the last one.
     */
    public function test_search_by_phone_parcel_and_goods(): void
    {
        $mug = $this->product(['name' => 'Red mug']);
        $order = $this->order(null, ['customer_first_name' => 'Eva', 'customer_last_name' => 'Nová', 'customer_phone' => '+420777123456', 'tracking_number' => 'ZX1', 'shipping_address' => 'Dlouhá 5'], [[$mug, 1]]);
        ShopShipment::create(['order_id' => $order->id, 'tracking_number' => 'DR-55']);
        $this->order($this->customer(['email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Malý']), ['customer_first_name' => 'Jan', 'customer_last_name' => 'Malý', 'customer_email' => 'jan@example.com', 'customer_phone' => '+420600000000'], [[$this->product(['name' => 'Lamp']), 1]]);
        $this->signIn($this->userWith(['shop-orders-view']));
        $found = fn (string $text) => array_column($this->getJson('/api/shop/orders?search=' . urlencode($text))->assertOk()->json('data'), 'id');
        foreach (['Nová Eva', '777 123 456', 'zx1', 'dr-55', 'mug red', 'dlouhá', (string) $order->id] as $text) {
            $this->assertContains($order->id, $found($text), $text);
        }
        $this->assertSame([$order->id], $found('Nová Eva'));
        $this->assertSame([], $found('Eva Lamp'));
    }
}
