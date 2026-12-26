<?php

/**
 * @file PickupStoreTest.php
 * @path api/tests/Apps/Shop/Feature/PickupStoreTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Stores of the e-shop for the customers and the staff: the choice of a store and its availability, goods taken from the store first, another warehouse chosen
 *   by hand, accounts limited to some warehouses.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Mail\ShopOrderConfirmation;
use App\Apps\Shop\Mail\ShopOrderProgress;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Support\Stock;
use App\Apps\Shop\Support\StockPlaces;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description Pickup in a chosen store and the staff of the warehouses.
 */
class PickupStoreTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var string[] */
    private const ALL = [
        'view-eshop', 'shop-stock-view', 'shop-stock-update', 'shop-warehouses-update', 'shop-orders-view', 'shop-orders-create', 'shop-orders-update', 'shop-orders-delete', 'shop-purchases-view',
        'shop-purchases-update',
    ];

    private ShopWarehouse $brno;
    private ShopWarehouse $praha;
    private ShopShippingMethod $pickup;
    private ShopPaymentMethod $payment;

    /**
     * @description Two stores with the pickup besides the main warehouse.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeCaptcha();
        ShopSiteSetting::create(['is_shop_active' => true, 'switched_off' => []]);
        $this->brno = ShopWarehouse::create(['name' => 'Prodejna Brno', 'type' => 'store', 'address' => 'Lipová 1, Brno', 'opening_hours' => 'Po–Pá 9–17', 'pickup' => true, 'sort_order' => 1]);
        $this->praha = ShopWarehouse::create(['name' => 'Prodejna Praha', 'type' => 'store', 'address' => 'Dlouhá 2, Praha', 'pickup' => true, 'sort_order' => 2]);
        $this->pickup = $this->shippingMethod(['shipping_type' => 'store', 'base_price' => 0, 'name' => 'Osobní odběr']);
        $this->payment = $this->paymentMethod();
    }

    /**
     * @description Goods with pieces in the main warehouse, in Brno and in Praha.
     * @param array{0: int, 1: int, 2: int} $pieces Pieces.
     * @param array<string, mixed> $attributes More of the product.
     * @return ShopProduct
     */
    private function goods(array $pieces, array $attributes = []): ShopProduct
    {
        $product = $this->product(['stock_quantity' => $pieces[0]] + $attributes);
        Stock::change($product->id, null, $pieces[1], 'receipt', ['warehouse_id' => $this->brno->id]);
        Stock::change($product->id, null, $pieces[2], 'receipt', ['warehouse_id' => $this->praha->id]);

        return $product->refresh();
    }

    /** @description Pieces for sale in the three places. */
    private function lies(ShopProduct $product): array
    {
        return array_values(StockPlaces::of($product->id, null, (int) $product->fresh()->stock_quantity));
    }

    /**
     * @description An order of the e-shop picked up in a store.
     * @param array<int, array{0: ShopProduct, 1: int}> $goods Goods and pieces.
     * @param array<string, mixed> $more More of the body.
     * @return \Illuminate\Testing\TestResponse
     */
    private function buy(array $goods, array $more = []): \Illuminate\Testing\TestResponse
    {
        $items = array_map(fn (array $line) => ['product_id' => $line[0]->id, 'quantity' => $line[1]], $goods);

        return $this->postJson('/api/shop/checkout/create-order', $more + ['email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222', 'country' => 'CZ',
            'payment_method_id' => $this->payment->id, 'shipping_method_id' => $this->pickup->id, 'items' => $items, 'terms_accepted' => true, 'total_amount' => 121 * array_sum(array_column($goods, 1))] + $this->captcha());
    }

    /** @description Waiting pieces by the name of the place. */
    private function sources(ShopOrder $order): array
    {
        return collect($this->getJson("/api/shop/orders/{$order->id}")->assertOk()->json('data.sources'))->mapWithKeys(fn ($place) => [$place['name'] => array_sum(array_column($place['items'], 'pieces'))])->all();
    }

    /**
     * @description The customer sees where the goods are - without numbers - and has to choose a store; the only one is chosen by itself. The order, its page and its e-mails know the store.
     * @input Goods in Brno only; a cart of 2 where Praha has 1; no store, a foreign one, Brno; then only one store with the pickup.
     * @output in_stock by the store; stock all / part / none; 422 ×2; pickup_point with the address; opening hours in the e-mails; the order without a choice.
     */
    public function test_customer_chooses_a_store(): void
    {
        [$mug, $pen] = [$this->goods([0, 3, 0]), $this->goods([5, 0, 1])];
        $stores = $this->getJson("/api/shop/public/products/{$mug->id}")->assertOk()->json('meta.pickup_stores');
        $this->assertSame([['Prodejna Brno', true], ['Prodejna Praha', false]], array_map(fn ($store) => [$store['name'], $store['in_stock']], $stores));
        $this->assertStringNotContainsString('pieces', json_encode($stores));

        $quote = fn (array $items) => array_column($this->postJson('/api/shop/checkout/quote', ['items' => $items, 'country' => 'CZ'])->assertOk()->json('data.pickup_stores'), 'stock', 'name');
        $this->assertSame(['Prodejna Brno' => 'all', 'Prodejna Praha' => 'none'], $quote([['product_id' => $mug->id, 'quantity' => 2]]));
        $this->assertSame(['Prodejna Brno' => 'none', 'Prodejna Praha' => 'part'], $quote([['product_id' => $pen->id, 'quantity' => 2]]));
        $this->assertSame(['Prodejna Brno' => 'none', 'Prodejna Praha' => 'part'], $quote([['product_id' => $pen->id, 'quantity' => 1], ['product_id' => $pen->id, 'quantity' => 1]]));

        $this->buy([[$mug, 2]])->assertStatus(422)->assertJsonValidationErrors(['pickup_warehouse_id']);
        $this->buy([[$mug, 2]], ['pickup_warehouse_id' => ShopWarehouse::main()->id])->assertStatus(422);
        $key = $this->buy([[$mug, 2]], ['pickup_warehouse_id' => $this->brno->id])->assertCreated()->json('meta.order_key');
        $order = ShopOrder::sole();
        $this->assertSame([$this->brno->id, 'Prodejna Brno, Lipová 1, Brno'], [$order->pickup_warehouse_id, $order->pickup_point]);
        $this->postJson("/api/shop/public/orders/{$order->order_number}", ['key' => $key])->assertOk()->assertJsonPath('data.pickup_store.opening_hours', 'Po–Pá 9–17')->assertJsonMissingPath('data.sources');
        $this->assertStringContainsString('Lipová 1, Brno – Po–Pá 9–17', (new ShopOrderConfirmation($order))->render());
        $this->assertStringContainsString('Lipová 1, Brno – Po–Pá 9–17', (new ShopOrderProgress($order, 'ready'))->render());

        $this->praha->update(['pickup' => false]);
        $this->buy([[$mug, 1]])->assertCreated();
        $this->assertSame($this->brno->id, ShopOrder::latest('id')->first()->pickup_warehouse_id);
        // Without more warehouses nobody asks about stores.
        ShopSiteSetting::first()->update(['switched_off' => ['warehouses']]);
        $this->getJson("/api/shop/public/products/{$mug->id}")->assertOk()->assertJsonMissingPath('meta.pickup_stores');
    }

    /**
     * @description Goods of a pickup are taken in the store first; what is missing comes from elsewhere and is in the store when the order is ready.
     * @input 3 pieces picked up in Praha that has 1, main 5; ready; back; the store closed meanwhile.
     * @output Praha 1 + main 2; then all in Praha without a parcel; the store cannot be closed while the order waits.
     */
    public function test_goods_are_taken_in_the_store_first(): void
    {
        $pen = $this->goods([5, 4, 1]);
        $this->buy([[$pen, 3]], ['pickup_warehouse_id' => $this->praha->id])->assertCreated();
        $this->signIn($this->userWith(self::ALL));
        $order = ShopOrder::sole();
        $this->assertSame([['Hlavní sklad' => 2, 'Prodejna Praha' => 1], [3, 4, 0]], [$this->sources($order), $this->lies($pen)]);
        $this->deleteJson("/api/shop/warehouses/{$this->praha->id}")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_WAREHOUSE_USED');

        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'ship'])->assertOk()->assertJsonPath('data.status', 'shipped')->assertJsonPath('data.shipments', []);
        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'processing', 'unusual_confirmed' => true])->assertOk();
        $this->assertSame([['Prodejna Praha' => 3], [3, 4, 0]], [$this->sources($order), $this->lies($pen)]);

        // A renamed store changes nothing in the order.
        $this->praha->update(['name' => 'Praha centrum']);
        $this->putJson("/api/shop/orders/{$order->id}", ['pickup_warehouse_id' => $this->praha->id, 'shipping_method_id' => $this->pickup->id, 'pickup_point' => 'x'])->assertOk()->assertJsonPath('data.pickup_point', 'Prodejna Praha, Dlouhá 2, Praha');

        // The administrator changes the store, the text of the place follows; another shipping method has none.
        $this->putJson("/api/shop/orders/{$order->id}", ['pickup_warehouse_id' => $this->brno->id])->assertOk()->assertJsonPath('data.pickup_point', 'Prodejna Brno, Lipová 1, Brno');
        $parcel = $this->shippingMethod(['name' => 'PPL', 'code' => 'carrier']);
        $this->putJson("/api/shop/orders/{$order->id}", ['shipping_method_id' => $parcel->id, 'pickup_point' => null, 'shipping_address' => 'Main 1', 'shipping_city' => 'Praha', 'shipping_postal_code' => '11000',
            'shipping_country' => 'CZ'])->assertOk()->assertJsonPath('data.pickup_warehouse_id', null);
    }

    /**
     * @description Somebody sends the goods from another warehouse than the proposed one.
     * @input 3 pieces waiting in the main one: 1 from Brno, all from Praha that has 1, the same place, nothing there, a sent order.
     * @output Brno 1 + main 2, the stock follows; 422 with 1 available and nothing changed; 422 ×2; SHOP_SOURCE_STATE.
     */
    public function test_another_warehouse_by_hand(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $pen = $this->goods([5, 4, 1]);
        $post = $this->shippingMethod(['name' => 'PPL', 'code' => 'carrier']);
        $this->buy([[$pen, 3]], ['shipping_method_id' => $post->id, 'address' => 'Main 1', 'city' => 'Praha', 'postal_code' => '11000', 'total_amount' => 368])->assertCreated();
        $order = ShopOrder::sole();
        [$main, $line, $url] = [ShopWarehouse::main()->id, $order->items()->value('id'), "/api/shop/orders/{$order->id}/sources"];
        $this->postJson($url, ['from' => $main, 'to' => $this->brno->id, 'items' => [['id' => $line, 'pieces' => 1]]])->assertOk();
        $this->assertSame([['Hlavní sklad' => 2, 'Prodejna Brno' => 1], [3, 3, 1]], [$this->sources($order), $this->lies($pen)]);
        $this->postJson($url, ['from' => $main, 'to' => $this->praha->id])->assertStatus(422)->assertJsonPath('available', 1);
        $this->assertSame([3, 3, 1], $this->lies($pen));
        $this->postJson($url, ['from' => $main, 'to' => $main])->assertStatus(422)->assertJsonValidationErrors(['to']);
        $this->postJson($url, ['from' => $this->praha->id, 'to' => $main])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_SOURCE_EMPTY');
        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'ship'])->assertOk();
        $this->postJson($url, ['from' => $main, 'to' => $this->brno->id])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_SOURCE_STATE');
    }

    /**
     * @description An account of a store sees only its stock, orders and documents and sends only its goods; without an assignment it sees all.
     * @input The account assigned to Brno; an order from both places, one from the main warehouse, one picked up in Brno; its own steps.
     * @output The two orders, the third 404; stock of Brno; a receipt needs the place and only Brno; the parcel only from Brno; bulk steps leave the foreign order out.
     */
    public function test_staff_of_a_store(): void
    {
        $this->signIn($boss = $this->userWith(self::ALL));
        $clerk = $this->userWith(array_diff(self::ALL, ['shop-warehouses-update']));
        $form = $this->brno->only(['name', 'type', 'address', 'opening_hours', 'sort_order']) + ['pickup' => true];
        $this->assertContains($clerk->id, array_column($this->getJson('/api/shop/warehouses/users')->assertOk()->json('data'), 'id'));
        $this->putJson("/api/shop/warehouses/{$this->brno->id}", $form + ['user_ids' => [$clerk->id]])->assertOk()->assertJsonPath('data.user_ids', [$clerk->id]);
        // A form without the accounts leaves them.
        $this->putJson("/api/shop/warehouses/{$this->brno->id}", $form)->assertOk()->assertJsonPath('data.user_ids', [$clerk->id]);

        [$mug, $pen] = [$this->goods([2, 3, 0], ['name' => 'Mug']), $this->goods([5, 0, 0], ['name' => 'Pen'])];
        $post = $this->shippingMethod(['name' => 'PPL', 'code' => 'carrier']);
        $away = ['shipping_method_id' => $post->id, 'address' => 'Main 1', 'city' => 'Praha', 'postal_code' => '11000'];
        $this->buy([[$mug, 5]], $away + ['total_amount' => 610])->assertCreated();
        $this->buy([[$pen, 1]], $away + ['total_amount' => 126])->assertCreated();
        $this->buy([[$pen, 1]], ['pickup_warehouse_id' => $this->brno->id])->assertCreated();
        [$both, $main, $picked] = ShopOrder::orderBy('id')->get()->all();

        $list = fn () => collect($this->getJson('/api/shop/orders?sort_by=id&sort_direction=asc')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$both->id, $main->id, $picked->id], $list());
        $this->assertSame([$both->id, $picked->id], collect($this->getJson("/api/shop/orders?sort_by=id&sort_direction=asc&warehouse_id={$this->brno->id}")->json('data'))->pluck('id')->all());

        $this->signIn($clerk);
        $this->assertSame([$both->id, $picked->id], $list());
        $this->getJson("/api/shop/orders/{$main->id}")->assertNotFound();
        $this->postJson("/api/shop/orders/{$main->id}/advance", ['step' => 'confirm'])->assertNotFound();
        $this->putJson("/api/shop/orders/{$main->id}", ['notes' => 'x'])->assertNotFound();
        $this->deleteJson("/api/shop/orders/{$main->id}")->assertNotFound();
        $this->assertSame(1, $this->postJson('/api/shop/orders/advance', ['ids' => [$both->id, $main->id], 'step' => 'confirm'])->assertOk()->json('data.done'));
        $packed = $this->postJson('/api/shop/orders/packing', ['ids' => [$both->id, $main->id]])->assertOk()->json('data.orders');
        $this->assertSame([[3, [['name' => 'Prodejna Brno', 'pieces' => 3]]]], array_map(fn ($order) => [$order['items'][0]['waiting'], $order['items'][0]['places']], $packed));
        $json = $this->postJson("/api/shop/orders/{$both->id}/advance", ['step' => 'ship'])->assertOk()->assertJsonPath('data.partly_sent', true)->json('data.shipments');
        $this->assertSame([['Prodejna Brno', 3]], array_map(fn ($parcel) => [$parcel['warehouse']['name'], $parcel['items'][0]['quantity']], $json));
        $this->postJson("/api/shop/orders/{$both->id}/advance", ['step' => 'ship', 'warehouse_id' => ShopWarehouse::main()->id])->assertStatus(422);

        // Goods of a pickup were brought from the main warehouse: the store has the order ready as a whole.
        $this->postJson("/api/shop/orders/{$picked->id}/advance", ['step' => 'ship', 'warehouse_id' => $this->brno->id])->assertOk()->assertJsonPath('data.status', 'shipped')->assertJsonPath('data.shipments', []);

        $this->assertSame([], array_column($this->getJson('/api/shop/stock?no_pagination=1')->assertOk()->json('data'), 'product_name'));
        $receipt = ['reason' => 'receipt', 'items' => [['product_id' => $pen->id, 'pieces' => 4]]];
        $this->postJson('/api/shop/stock/movements', $receipt)->assertStatus(422)->assertJsonValidationErrors(['warehouse_id']);
        $this->postJson('/api/shop/stock/movements', $receipt + ['warehouse_id' => $this->praha->id])->assertStatus(422);
        $this->postJson('/api/shop/stock/movements', $receipt + ['warehouse_id' => $this->brno->id])->assertCreated();
        $this->getJson("/api/shop/stock/item?product_id={$pen->id}")->assertOk()->assertJsonPath('data.row.available', 4)->assertJsonCount(1, 'data.places');
        $this->assertSame(['Prodejna Brno'], array_values(array_unique(array_column(array_column($this->getJson('/api/shop/stock/movements')->json('data'), 'warehouse'), 'name'))));
        // The goods may go to a store of somebody else.
        $this->postJson('/api/shop/stock/transfers', ['from' => $this->brno->id, 'to' => $this->praha->id, 'items' => [['product_id' => $pen->id, 'pieces' => 1]]])->assertCreated();
        $this->postJson('/api/shop/stock/transfers', ['from' => $this->praha->id, 'to' => $this->brno->id, 'items' => [['product_id' => $pen->id, 'pieces' => 1]]])->assertStatus(422);
        $this->postJson('/api/shop/stocktakes', ['name' => 'X'])->assertStatus(422);
        $this->getJson('/api/shop/warehouses/users')->assertForbidden();
        $this->assertSame(['Prodejna Brno'], collect($this->getJson('/api/shop/warehouses?no_pagination=1')->json('data'))->where('mine', true)->pluck('name')->all());

        $this->signIn($boss);
        $taking = $this->postJson('/api/shop/stocktakes', ['name' => 'Main'])->assertCreated()->json('data.id');
        $this->signIn($clerk);
        $this->getJson("/api/shop/stocktakes/{$taking}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/shop/stocktakes')->assertOk()->json('data'));
    }
}
