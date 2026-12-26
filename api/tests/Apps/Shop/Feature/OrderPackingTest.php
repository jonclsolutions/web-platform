<?php

/**
 * @file OrderPackingTest.php
 * @path tests/Apps/Shop/Feature/OrderPackingTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the goods for the picking list and the packing slips.
 * @dependencies ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopWithdrawal;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description POST shop/orders/packing.
 */
class OrderPackingTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description Waiting pieces with the codes, also of goods in the trash; without prices; the texts of the slip in the language of the order.
     * @input An order with 3 mugs of a variant and a lamp, one mug has left, the lamp is in the trash; an unknown id; no ids; no permission.
     * @output in the detail only the own codes; 2 mugs and a lamp with the codes, the parcel, the names of the buyer; the unknown one left out; 422; 403.
     */
    public function test_goods_to_pack(): void
    {
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update']));
        $lamp = $this->product(['name' => 'Lamp', 'sku' => 'L-1', 'ean' => '4006381333931']);
        $mug = $this->product(['name' => 'Mug', 'sku' => 'M-1', 'ean' => '10614141000415']);
        $red = $this->variant($mug, ['variant_name' => 'Red', 'sku_variant' => null, 'ean' => '96385074']);
        $order = $this->order(null, ['status' => 'processing', 'payment_status' => 'paid', 'shipping_address' => 'Long 1', 'shipping_city' => 'Brno', 'customer_note' => 'Ring twice'], [[$mug, 3, $red], [$lamp, 1]]);
        $order->items()->where('product_id', $mug->id)->update(['buyer_product_name' => 'Tasse']);
        [$mugs, $lamps] = $order->items()->orderBy('id')->pluck('id')->all();
        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'ship', 'items' => [['id' => $mugs, 'quantity' => 1]]])->assertOk()
            ->assertJsonPath('data.items.0.ean', '96385074')->assertJsonPath('data.items.0.sku', null)->assertJsonPath('data.items.1.sku', 'L-1');
        $lamp->delete();

        $row = $this->postJson('/api/shop/orders/packing', ['ids' => [$order->id, 99999]])->assertOk()->assertJsonCount(1, 'data.orders')->json('data.orders.0');
        $this->assertSame(['ready', 'Ring twice', 'Brno'], [$row['state'], $row['customer_note'], $row['delivery']['city']]);
        $this->assertSame([
            ['id' => $mugs, 'name' => 'Mug – Red', 'buyer_name' => 'Tasse – Red', 'quantity' => 3, 'waiting' => 2, 'places' => [], 'sku' => 'M-1', 'ean' => '96385074'],
            ['id' => $lamps, 'name' => 'Lamp', 'buyer_name' => 'Lamp', 'quantity' => 1, 'waiting' => 1, 'places' => [], 'sku' => 'L-1', 'ean' => '4006381333931'],
        ], $row['items']);
        $this->assertSame([['order_item_id' => $mugs, 'quantity' => 1]], $row['parcels'][0]['items']);
        $this->assertSame('Číslo objednávky', $row['labels']['order_number']);
        $this->assertStringNotContainsString('price', json_encode($row));

        $this->postJson('/api/shop/orders/packing')->assertStatus(422);
        $this->signIn($this->userWith(['shop-products-view']));
        $this->postJson('/api/shop/orders/packing', ['ids' => [$order->id]])->assertForbidden();
    }

    /**
     * @description Orders that should not be packed say why.
     * @input Not paid; not paid with the payment at the handover; paid with an open withdrawal; sent; canceled.
     * @output unpaid; ready; withdrawn; nothing ×2.
     */
    public function test_orders_that_should_wait(): void
    {
        $this->signIn($this->userWith(['shop-orders-view']));
        $lamp = $this->product();
        $cash = $this->paymentMethod(['code' => 'cash_on_delivery']);
        $make = fn (array $attributes) => $this->order(null, $attributes, [[$lamp, 1]]);
        $orders = [
            $make(['payment_status' => 'pending']), $make(['payment_status' => 'pending', 'payment_method_id' => $cash->id]), $withdrawn = $make(['payment_status' => 'paid']),
            $make(['status' => 'shipped', 'payment_status' => 'paid']), $make(['status' => 'canceled']),
        ];
        ShopWithdrawal::create(['order_id' => $withdrawn->id, 'order_number' => $withdrawn->order_number, 'name' => 'Eva', 'email' => 'eva@example.com', 'lang' => 'cz', 'status' => 'new']);
        $ids = array_map(fn ($order) => $order->id, $orders);
        $this->assertSame(['unpaid', 'ready', 'withdrawn', 'nothing', 'nothing'], array_column($this->postJson('/api/shop/orders/packing', ['ids' => $ids])->assertOk()->json('data.orders'), 'state'));
    }
}
