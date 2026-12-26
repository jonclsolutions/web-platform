<?php

/**
 * @file OrderParcelsTest.php
 * @path tests/Apps/Shop/Feature/OrderParcelsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of an order sent in more parts: parcels, e-mails, the page of the buyer, the stock, returns, mistakes and the form.
 * @dependencies ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopShipment;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Services\StockOverview;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description The step "ship" with chosen goods and /api/shop/orders/{id}/shipments.
 */
class OrderParcelsTest extends TestCase
{
    use ShopFixtures;

    private ShopProduct $mug;
    private ShopProduct $book;
    private ShopOrder $order;

    /** @description An order for 3 mugs and 1 book (set aside, 7 and 9 left for sale) by a carrier, and a person who may change it. */
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mug = $this->product(['name' => 'Mug', 'stock_quantity' => 7]);
        $this->book = $this->product(['name' => 'Book', 'stock_quantity' => 9]);
        $this->order = $this->order(null, ['customer_email' => 'eva@example.com', 'tracking_number' => 'OLD', 'payment_method_id' => $this->paymentMethod()->id,
            'shipping_method_id' => $this->shippingMethod(['tracking_url' => 'https://carrier.example/?id={T}'])->id], [[$this->mug, 3], [$this->book, 1]]);
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update', 'shop-orders-delete', 'shop-delete-permanently']));
    }

    /** @description Sends goods: pieces by line, null = everything. */
    private function ship(?array $pieces = null, array $more = [])
    {
        return $this->postJson("/api/shop/orders/{$this->order->id}/advance", ['step' => 'ship'] + $more
            + ($pieces === null ? [] : ['items' => array_map(fn ($quantity, $item) => ['id' => $item->id, 'quantity' => $quantity], $pieces, $this->order->items->all())]));
    }

    /** @description Pieces for sale and pieces in orders of a product. */
    private function stock(ShopProduct $product): array
    {
        return [$product->fresh()->stock_quantity, (int) StockOverview::row($product->id, null)->reserved];
    }

    /**
     * @description Two parcels: the order waits until the last one, each has its number and e-mail, the buyer sees both.
     * @input 2 mugs with a number and an e-mail; the rest by the step without lines; delivered.
     * @output processing, partly sent; e-mail "a part" with the goods and the link; the buyer's page; the reserved pieces go down at once, the ones
     *   for sale never move; shipped with two parcels, e-mail "sent"; the GDPR export; a sent order cannot be deleted for good.
     */
    public function test_two_parcels(): void
    {
        $this->assertSame([7, 3], $this->stock($this->mug));
        $this->ship([2, 0], ['tracking_number' => 'A 1', 'notify' => true])->assertOk()->assertJsonPath('data.status', 'processing')->assertJsonPath('data.partly_sent', true)
            ->assertJsonPath('data.tracking_number', null)->assertJsonPath('data.shipped_at', null)->assertJsonPath('meta.notified', true)
            ->assertJsonPath('data.shipments.0.tracking_url', 'https://carrier.example/?id=A%201')
            ->assertJsonPath('data.shipments.0.items', [['order_item_id' => $this->order->items[0]->id, 'quantity' => 2]]);
        $this->assertShopLog('update', 'ship (a part)');
        Mail::assertQueued(ShopOrderProgress::class, fn ($mail) => $mail->kind === 'shipped_part' && str_contains($html = $mail->render(), 'Odeslali jsme část') && str_contains($html, '2 × Mug') && str_contains($html, 'id=A%201') && ! str_contains($html, 'Book'));
        $this->assertSame([[7, 1], [9, 1]], [$this->stock($this->mug), $this->stock($this->book)]);
        $this->getJson('/api/shop/orders')->assertJsonPath('data.0.partly_sent', true)->assertJsonPath('data.0.must_be_kept', true);
        $this->postJson("/api/shop/public/orders/{$this->order->order_number}", ['key' => $this->order->accessKey()])->assertOk()
            ->assertJsonPath('data.partly_sent', true)->assertJsonPath('data.parcels.0.items', [['name' => 'Mug', 'variant' => null, 'quantity' => 2]]);

        $this->ship(null, ['tracking_number' => 'B 2', 'notify' => true])->assertOk()->assertJsonPath('data.status', 'shipped')->assertJsonPath('data.partly_sent', false)
            ->assertJsonCount(2, 'data.shipments')->assertJsonPath('data.shipments.1.tracking_number', 'B 2');
        Mail::assertQueued(ShopOrderProgress::class, fn ($mail) => $mail->kind === 'shipped' && str_contains($html = $mail->render(), '1 × Mug') && str_contains($html, '1 × Book') && str_contains($html, 'id=B%202'));
        $this->assertSame([7, 0], $this->stock($this->mug));
        $this->postJson("/api/shop/orders/{$this->order->id}/advance", ['step' => 'deliver'])->assertOk();
        $this->order->fresh()->anonymize();
        $this->assertSame(0, ShopShipment::whereNotNull('tracking_number')->count());
    }

    /**
     * @description What cannot be sent; everything at once makes no parcel.
     * @input 4 mugs; nothing; a line of another order; a part of an order picked up in the store; everything with a number.
     * @output 422 ×4 without a parcel; shipped, the number at the order, no parcel.
     */
    public function test_rules(): void
    {
        $foreign = $this->order(null, [], [[$this->mug, 1]])->items()->first();
        $this->ship([4, 0])->assertStatus(422)->assertJsonValidationErrors(['items']);
        $this->ship([0, 0])->assertStatus(422);
        $this->postJson("/api/shop/orders/{$this->order->id}/advance", ['step' => 'ship', 'items' => [['id' => $foreign->id, 'quantity' => 1]]])->assertStatus(422);
        $carrier = $this->order->shipping_method_id;
        $this->order->update(['shipping_method_id' => $this->shippingMethod(['code' => 'store', 'shipping_type' => ShopShippingMethod::STORE_PICKUP])->id]);
        $this->ship([1, 0])->assertStatus(422);
        $this->order->update(['shipping_method_id' => $carrier]);
        $this->ship([3, 1], ['tracking_number' => 'C'])->assertOk()->assertJsonPath('data.status', 'shipped')->assertJsonPath('data.tracking_number', 'C')->assertJsonPath('data.shipments', []);
        $this->assertSame(0, ShopShipment::count());
    }

    /**
     * @description The rest is canceled: only what waited comes back to the stock, the sent goods by a return; opened again it takes the same pieces.
     * @input 2 of 3 mugs sent and one of them returned; canceled; opened again; to the trash and back; canceled, the other mug returned.
     * @output for sale 7 → 8 (returned) → 9 and the book 10 → 8 and 9 → the same after the trash → 10, never more than was there.
     */
    public function test_cancel_the_rest(): void
    {
        $url = "/api/shop/orders/{$this->order->id}";
        [$mug, $book] = $this->order->items->modelKeys();
        $return = fn (int $pieces) => $this->postJson("{$url}/return", ['items' => [['id' => $mug, 'restock' => $pieces, 'discard' => 0]], 'set_returned' => true]);
        $return(1)->assertStatus(422);
        $this->ship([2, 0])->assertOk();
        $return(3)->assertStatus(422);
        $return(1)->assertOk()->assertJsonPath('data.status', 'processing');
        $this->assertSame([8, 1], $this->stock($this->mug));

        $cancel = fn () => $this->postJson("{$url}/advance", ['step' => 'cancel'])->assertOk();
        $cancel();
        $this->assertSame([[9, 0], [10, 0]], [$this->stock($this->mug), $this->stock($this->book)]);
        $this->putJson($url, $this->form(['status' => 'processing', 'unusual_confirmed' => true]))->assertOk();
        $this->assertSame([[8, 1], [9, 1]], [$this->stock($this->mug), $this->stock($this->book)]);
        $this->deleteJson("{$url}?confirmed=1")->assertNoContent();
        $this->assertSame([[9, 0], [10, 0]], [$this->stock($this->mug), $this->stock($this->book)]);
        $this->permanently("{$url}?force_delete=1")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_ORDER_KEPT');
        $this->postJson("{$url}/restore")->assertOk();
        $this->assertSame([[8, 1], [9, 1]], [$this->stock($this->mug), $this->stock($this->book)]);
        $cancel();
        $return(1)->assertOk()->assertJsonPath('data.status', 'returned');
        $this->assertSame([[10, 0], [10, 0]], [$this->stock($this->mug), $this->stock($this->book)]);
        $return(1)->assertStatus(422);
    }

    /**
     * @description A parcel entered by mistake is taken back, a number corrected; not when its goods came back or the order is finished.
     * @input 1 mug; its number changed; the rest; the last parcel taken back; the first one after its mug returned; delivered; foreign parcel; without the permission.
     * @output the new number; processing again with the pieces reserved; 422 ×2; 404; 403.
     */
    public function test_mistakes(): void
    {
        $url = "/api/shop/orders/{$this->order->id}/shipments/";
        $first = $this->ship([1, 0])->json('data.shipments.0.id');
        $this->putJson($url . $first, ['tracking_number' => 'NEW'])->assertOk()->assertJsonPath('data.shipments.0.tracking_number', 'NEW');
        $second = $this->ship()->assertJsonPath('data.status', 'shipped')->json('data.shipments.1.id');
        $this->deleteJson($url . $second)->assertOk()->assertJsonPath('data.status', 'processing')->assertJsonPath('data.shipped_at', null)->assertJsonCount(1, 'data.shipments');
        $this->assertSame([7, 2], $this->stock($this->mug));
        $this->postJson("/api/shop/orders/{$this->order->id}/return", ['items' => [['id' => $this->order->items[0]->id, 'restock' => 0, 'discard' => 1]]])->assertOk();
        $this->deleteJson($url . $first)->assertStatus(422)->assertJsonValidationErrors(['shipment']);
        $second = $this->ship()->json('data.shipments.1.id');
        $this->postJson("/api/shop/orders/{$this->order->id}/advance", ['step' => 'deliver'])->assertOk();
        $this->deleteJson($url . $second)->assertStatus(422);
        $other = $this->order();
        $this->deleteJson("/api/shop/orders/{$other->id}/shipments/{$first}")->assertNotFound();
        $this->putJson("/api/shop/orders/{$other->id}/shipments/{$first}", ['tracking_number' => 'X'])->assertNotFound();
        $this->signIn($this->userWith(['shop-orders-view']));
        $this->deleteJson($url . $first)->assertForbidden();
        $this->putJson($url . $first, ['tracking_number' => 'X'])->assertForbidden();
    }

    /**
     * @description The form of a partly sent order: sent pieces cannot be taken from it, "sent" closes the rest, back to the preparation = nothing was sent.
     * @input 2 mugs sent; 1 mug in the form; the mugs removed; 5 mugs and a number of the order; the state sent; the state being prepared.
     * @output 422 ×2; 2 more pieces set aside, the number ignored; the last parcel with 3 mugs and the book; no parcels and the same pieces for sale.
     */
    public function test_form(): void
    {
        $this->ship([2, 0])->assertOk();
        $url = "/api/shop/orders/{$this->order->id}";
        [$mug, $book] = $this->order->items->modelKeys();
        $lines = fn (int $mugs) => ['items' => [['id' => $mug, 'product_id' => $this->mug->id, 'quantity' => $mugs, 'unit_price' => 121], ['id' => $book, 'product_id' => $this->book->id, 'quantity' => 1, 'unit_price' => 121]]];
        $this->putJson($url, $this->form($lines(1)))->assertStatus(422)->assertJsonValidationErrors(['items']);
        $this->putJson($url, $this->form(['delete_items' => [$mug]]))->assertStatus(422);
        $this->putJson($url, $this->form(['tracking_number' => 'Z'] + $lines(5)))->assertOk()->assertJsonPath('data.tracking_number', null);
        $this->assertSame([5, 3], $this->stock($this->mug));
        $this->putJson($url, $this->form(['status' => 'shipped', 'unusual_confirmed' => true]))->assertOk();
        $this->assertSame([['quantity' => 3], ['quantity' => 1]], ShopShipment::latest('id')->first()->items->map->only('quantity')->all());
        $this->assertSame([5, 0], $this->stock($this->mug));
        $this->putJson($url, $this->form(['status' => 'processing', 'unusual_confirmed' => true]))->assertOk();
        $this->assertSame([[5, 5], 0], [$this->stock($this->mug), ShopShipment::count()]);
    }

    /** @description Body of the form of the order with changed fields. */
    private function form(array $changes): array
    {
        return $changes + ['status' => 'processing', 'payment_status' => 'pending', 'payment_method_id' => $this->order->payment_method_id, 'shipping_method_id' => $this->order->shipping_method_id,
            'first_name' => 'Eva', 'last_name' => 'Nova', 'email' => 'eva@example.com', 'shipping_address' => 'Main 1', 'shipping_city' => 'Praha', 'shipping_postal_code' => '11000', 'shipping_country' => 'CZ'];
    }
}
