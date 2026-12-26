<?php

/**
 * @file PurchaseOrderTest.php
 * @path tests/Apps/Shop/Feature/PurchaseOrderTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the orders at the suppliers: what to order, the course of an order, receipt to the stock, permissions.
 * @dependencies ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Models\ShopStockMovement;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/purchase-orders.
 */
class PurchaseOrderTest extends TestCase
{
    use ShopFixtures;

    /** @description Address of the API. */
    private const URL = '/api/shop/purchase-orders';

    /**
     * @description Signs in an administrator of the purchases and of the stock.
     * @return void
     */
    private function buyer(): void
    {
        $this->signIn($this->userWith(['shop-purchases-view', 'shop-purchases-update', 'shop-stock-view', 'shop-stock-update']));
    }

    /**
     * @description Proposed are the goods of the supplier at / below their level, with the ones on the way counted in.
     * @input Level 5: lamp with 2 pieces and the smallest quantity 12, mug with 3 (2 ordered), pen with 4 (4 ordered), box with 20, a variant sold out without a
     *   level, an inactive one, one of another supplier and one without a supplier.
     * @output lamp 12, mug 5, pen 0, box 0, variant 1, inactive 0; without a supplier 0; the other supplier's not there; code of the variant, its price from the product; price of the lamp.
     */
    public function test_proposes_what_to_order(): void
    {
        $this->buyer();
        [$supplier, $other] = [$this->supplier(['name' => 'Alfa']), $this->supplier(['name' => 'Beta'])];
        $goods = fn (string $name, int $pieces, array $more = []) => $this->product($more + ['name' => $name, 'supplier_id' => $supplier->id, 'stock_quantity' => $pieces, 'stock_warning_level' => 5]);
        $lamp = $goods('Lamp', 2, ['supplier_min_quantity' => 12, 'supplier_code' => 'AL-1', 'supplier_delivery_days' => 7]);
        ShopProductPrice::where('product_id', $lamp->id)->update(['cost_price_eur' => 3.5]);
        [$mug, $pen] = [$goods('Mug', 3), $goods('Pen', 4)];
        $goods('Box', 20);
        $this->variant($shirt = $goods('Shirt', 0, ['supplier_code' => 'SH']), ['variant_name' => 'M', 'stock_quantity' => 0, 'supplier_code' => 'SH-M']);
        $goods('Old', 0, ['is_active' => false]);
        $this->product(['name' => 'Foreign', 'supplier_id' => $other->id, 'stock_quantity' => 0]);
        $this->product(['name' => 'Free', 'stock_quantity' => 0]);
        $this->postJson(self::URL, ['supplier_id' => $supplier->id, 'ordered' => true, 'items' => [['product_id' => $mug->id, 'quantity' => 2], ['product_id' => $pen->id, 'quantity' => 4]]])->assertCreated();

        $rows = collect($this->getJson(self::URL . "/goods?supplier_id={$supplier->id}")->assertOk()->json('data'))->keyBy('product_name');
        $this->assertEquals(['Lamp' => 12, 'Mug' => 5, 'Pen' => 0, 'Box' => 0, 'Shirt' => 1, 'Old' => 0, 'Free' => 0], $rows->map(fn ($row) => $row['proposed'])->all());
        $this->assertSame(['AL-1', 7, 3.5], [$rows['Lamp']['supplier_code'], $rows['Lamp']['delivery_days'], $rows['Lamp']['unit_cost']]);
        $this->assertSame(['SH-M', 60], [$rows['Shirt']['supplier_code'], $rows['Shirt']['unit_cost']]);
        $this->assertSame(4, collect($this->getJson('/api/shop/stock?no_pagination=true')->json('data'))->firstWhere('product_name', 'Pen')['on_the_way']);
        $this->getJson(self::URL . '/goods')->assertStatus(422);
        $this->assertSame(['Alfa', 'Beta'], array_column($this->getJson(self::URL . '/suppliers')->assertOk()->json('data'), 'name'));
        $this->assertNotNull($shirt->fresh());
    }

    /**
     * @description The whole course: a draft is changed and sent, the goods come in two parts, the last one closes the order.
     * @input Lamp 5 pieces and mug 3; the draft changed to lamp 10, sent; lamp 4 for 2.20 with a delivery note and the price stored; then lamp 6 and mug 4.
     * @output PO-<year>-0001 and its total; after sending the goods stay, the note changes; partial, then received; stock 5 + 10 and 3 + 4; movements with the
     *   document; the purchase price; nothing more to do; log.
     */
    public function test_course_of_an_order(): void
    {
        $this->buyer();
        $supplier = $this->supplier(['name' => 'Alfa', 'email' => 'alfa@example.com']);
        [$lamp, $mug] = [$this->product(['name' => 'Lamp', 'stock_quantity' => 5]), $this->product(['name' => 'Mug', 'stock_quantity' => 3])];
        $body = fn (int $lamps, array $more = []) => $more + ['supplier_id' => $supplier->id, 'items' => [['product_id' => $lamp->id, 'quantity' => $lamps, 'unit_cost' => 2.5], ['product_id' => $mug->id, 'quantity' => 3]]];

        $order = $this->postJson(self::URL, $body(1))->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $this->assertSame('PO-' . now()->format('Y') . '-0001', $order['number']);
        $url = self::URL . "/{$order['id']}";
        $this->postJson("{$url}/receive", ['items' => [['id' => $order['items'][0]['id'], 'pieces' => 1]]])->assertStatus(422);
        $sent = $this->putJson($url, $body(10, ['ordered' => true, 'expected_on' => '2099-01-15']))->assertOk()->assertJsonPath('data.status', 'ordered')
            ->assertJsonPath('data.total_cost', 25)->assertJsonPath('data.pieces', 13)->assertJsonPath('data.supplier.email', 'alfa@example.com')->json('data');
        $this->putJson($url, $body(99, ['note' => 'By phone', 'expected_on' => '2099-01-20']))->assertOk()->assertJsonPath('data.items.0.quantity', 10)
            ->assertJsonPath('data.note', 'By phone')->assertJsonPath('data.expected_on', '2099-01-20');
        $this->deleteJson($url)->assertStatus(422);

        [$first, $second] = array_column($sent['items'], 'id');
        $this->postJson("{$url}/receive", ['items' => [['id' => $first, 'pieces' => 4, 'unit_cost' => 2.2]], 'document' => 'DL 7', 'update_cost' => true])->assertOk()
            ->assertJsonPath('data.status', 'partial')->assertJsonPath('data.items.0.missing', 6);
        $this->assertEquals(2.2, ShopProductPrice::where('product_id', $lamp->id)->value('cost_price_eur'));
        $this->postJson("{$url}/receive", ['items' => [['id' => $first, 'pieces' => 6], ['id' => 999, 'pieces' => 1]]])->assertStatus(422);
        // One piece more than ordered has to be confirmed.
        $all = ['items' => [['id' => $first, 'pieces' => 6], ['id' => $second, 'pieces' => 4]]];
        $this->postJson("{$url}/receive", $all)->assertStatus(409)->assertJsonPath('error_code', 'SHOP_PURCHASE_OVER')->assertJsonPath('items.0.pieces', 4)->assertJsonCount(1, 'items');
        $this->postJson("{$url}/receive", $all + ['over_confirmed' => true])->assertOk()
            ->assertJsonPath('data.status', 'received')->assertJsonPath('data.received_pieces', 14);

        $this->assertSame([15, 7], [$lamp->fresh()->stock_quantity, $mug->fresh()->stock_quantity]);
        $this->assertSame([['receipt', 4, 'DL 7', $order['number']], ['receipt', 6, $order['number'], $order['number']], ['receipt', 4, $order['number'], $order['number']]],
            ShopStockMovement::where('reason', 'receipt')->orderBy('id')->get()->map(fn ($m) => [$m->reason, $m->pieces, $m->document, $m->note])->all());
        $this->postJson("{$url}/close")->assertStatus(422);
        $this->putJson($url, ['note' => 'x'])->assertStatus(422);
        $this->assertShopLog('update', $order['number']);
    }

    /**
     * @description The rest that will not come: a partly received order is received, one without goods is canceled, a draft is deleted.
     * @input close of both; delete of a draft; goods on two lines; a deleted supplier
     * @output received, canceled, gone; 422 ×2; nothing on the way
     */
    public function test_closing_and_refusals(): void
    {
        $this->buyer();
        $supplier = $this->supplier();
        $lamp = $this->product(['name' => 'Lamp', 'stock_quantity' => 0]);
        $create = fn (array $more = []) => $this->postJson(self::URL, $more + ['supplier_id' => $supplier->id, 'ordered' => true, 'items' => [['product_id' => $lamp->id, 'quantity' => 5]]]);
        [$part, $none, $draft] = [$create()->json('data'), $create()->json('data'), $create(['ordered' => false])->json('data')];
        $this->postJson(self::URL . "/{$part['id']}/receive", ['items' => [['id' => $part['items'][0]['id'], 'pieces' => 2]]])->assertOk();
        $this->postJson(self::URL . "/{$part['id']}/close")->assertOk()->assertJsonPath('data.status', 'received');
        $this->postJson(self::URL . "/{$none['id']}/close")->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->deleteJson(self::URL . "/{$draft['id']}")->assertOk();
        $this->assertDatabaseCount('shop_purchase_orders', 2);
        $this->assertDatabaseCount('shop_purchase_order_items', 2);
        $this->assertSame(0, $this->getJson('/api/shop/stock?no_pagination=true')->json('data.0.on_the_way'));

        $create(['items' => [['product_id' => $lamp->id, 'quantity' => 1], ['product_id' => $lamp->id, 'quantity' => 2]]])->assertStatus(422)->assertJsonValidationErrors(['items.1.product_id']);
        $supplier->delete();
        $create()->assertStatus(422)->assertJsonValidationErrors(['supplier_id']);
    }

    /**
     * @description Late orders in the list and among the notifications; who only looks cannot order, who has no stock permission cannot receive.
     * @input Orders expected yesterday, tomorrow, yesterday but received; preset late; view only; purchases only
     * @output one order; count 1 with the link; 403s
     */
    public function test_late_orders_and_permissions(): void
    {
        foreach ([['ordered', '-1 day'], ['partial', '+1 day'], ['received', '-1 day']] as $i => [$status, $day]) {
            ShopPurchaseOrder::create(['number' => "PO-{$i}", 'supplier_name' => 'Alfa', 'status' => $status, 'expected_on' => now()->modify($day)]);
        }
        $this->signIn($this->userWith(['view-eshop', 'shop-purchases-view']));
        $this->assertSame(['PO-0'], array_column($this->getJson(self::URL . '?preset=late')->assertOk()->json('data'), 'number'));
        $kind = collect($this->getJson('/api/core/notifications')->json('data.kinds'))->firstWhere('kind', 'shop_purchases_late');
        $this->assertSame([1, '/admin/shop/purchase-orders?preset=late'], [$kind['count'], $kind['link']]);
        $this->postJson(self::URL, [])->assertForbidden();
        $this->postJson(self::URL . '/1/receive', [])->assertForbidden();
        $this->postJson(self::URL . '/1/close')->assertForbidden();
        $this->deleteJson(self::URL . '/1')->assertForbidden();
        $this->signIn($this->userWith(['shop-purchases-view', 'shop-purchases-update']));
        $this->postJson(self::URL . '/1/receive', [])->assertForbidden();
        $this->signIn($this->userWith(['shop-stock-view']));
        $this->getJson(self::URL)->assertForbidden();
    }
}
