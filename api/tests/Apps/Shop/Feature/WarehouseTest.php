<?php

/**
 * @file WarehouseTest.php
 * @path api/tests/Apps/Shop/Feature/WarehouseTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description More warehouses and stores: the records, pieces in the single places (receipts, transfers, stock-takings, purchase orders), where the goods of an
 *   order are taken from, parcels from more places and what comes back.
 * @dependencies Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Services\OrderSources;
use App\Apps\Shop\Support\Stock;
use App\Apps\Shop\Support\StockPlaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/warehouses, /api/shop/stock/transfers and the orders with more warehouses.
 */
class WarehouseTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /** @var string[] */
    private const ALL = [
        'view-eshop', 'shop-stock-view', 'shop-stock-update', 'shop-warehouses-update', 'shop-orders-view', 'shop-orders-create', 'shop-orders-update', 'shop-orders-delete',
        'shop-purchases-view', 'shop-purchases-update', 'shop-sales-settings-view', 'shop-sales-settings-update', 'shop-products-view', 'shop-products-update', 'shop-delete-permanently',
    ];

    /** @var ShopWarehouse A second place. */
    private ShopWarehouse $store;

    /**
     * @description An e-shop with all parts on and a store in Brno besides the main warehouse.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        ShopSiteSetting::create(['is_shop_active' => true, 'switched_off' => []]);
        $this->store = ShopWarehouse::create(['name' => 'Prodejna Brno', 'type' => 'store', 'address' => 'Lipová 1, Brno', 'sort_order' => 1]);
        $this->signIn($this->userWith(self::ALL));
    }

    /**
     * @description Goods with pieces in both places.
     * @param int $main Pieces in the main warehouse.
     * @param int $store Pieces in the store.
     * @param array<string, mixed> $attributes More of the product.
     * @return ShopProduct
     */
    private function goods(int $main, int $store, array $attributes = []): ShopProduct
    {
        $product = $this->product(['stock_quantity' => $main] + $attributes);
        Stock::change($product->id, null, $store, 'receipt', ['warehouse_id' => $this->store->id]);

        return $product->refresh();
    }

    /**
     * @description Pieces for sale in the main warehouse and in the store.
     * @param ShopProduct $product The goods.
     * @return array{0: int, 1: int}
     */
    private function lies(ShopProduct $product): array
    {
        return array_values(StockPlaces::of($product->id, null, (int) $product->fresh()->stock_quantity));
    }

    /**
     * @description A new order from the administration.
     * @param array<int, array{0: ShopProduct, 1: int}> $goods Goods and pieces.
     * @return ShopOrder
     */
    private function ordered(array $goods): ShopOrder
    {
        $id = $this->postJson('/api/shop/orders', [
            'email' => 'eva@example.com', 'first_name' => 'Eva', 'last_name' => 'Nová', 'phone' => '777111222', 'status' => 'pending', 'payment_status' => 'pending', 'shipping_address' => 'Main 1',
            'shipping_city' => 'Praha', 'shipping_postal_code' => '11000', 'shipping_country' => 'CZ', 'payment_method_id' => ShopPaymentMethod::value('id') ?? $this->paymentMethod()->id,
            'shipping_method_id' => ShopShippingMethod::value('id') ?? $this->shippingMethod()->id,
            'items' => array_map(fn (array $line) => ['product_id' => $line[0]->id, 'quantity' => $line[1], 'unit_price' => 121], $goods),
        ])->assertCreated()->json('data.id');

        return ShopOrder::findOrFail($id);
    }

    /**
     * @description Pieces of an order waiting by the place, from its detail.
     * @param ShopOrder $order The order.
     * @return array<string, int>
     */
    private function sources(ShopOrder $order): array
    {
        return collect($this->getJson("/api/shop/orders/{$order->id}")->assertOk()->json('data.sources'))->mapWithKeys(fn ($place) => [$place['name'] => array_sum(array_column($place['items'], 'pieces'))])->all();
    }

    /**
     * @description Records: the main one always exists, a place for the pickup needs its address, a place with goods cannot be closed and one the books name is never
     *   deleted for good; permissions; the part of the e-shop.
     * @input A new place without an address; edited main one; closing with goods and empty; deleting for good; only shop-stock-view; the part off.
     * @output 422; 200; SHOP_WAREHOUSE_USED, 204; SHOP_WAREHOUSE_HISTORY; 403; SHOP_FEATURE_USED, then 404 of the pages.
     */
    public function test_records(): void
    {
        $main = ShopWarehouse::main();
        $this->postJson('/api/shop/warehouses', ['name' => 'Olomouc', 'type' => 'store', 'pickup' => true])->assertStatus(422)->assertJsonValidationErrors(['address']);
        $id = $this->postJson('/api/shop/warehouses', ['name' => 'Olomouc', 'type' => 'store', 'pickup' => true, 'address' => 'Dlouhá 1, Olomouc'])->assertCreated()->json('data.id');
        $this->postJson('/api/shop/warehouses', ['name' => 'Olomouc', 'type' => 'store', 'pickup' => false])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->putJson("/api/shop/warehouses/{$main->id}", ['name' => 'Centrála', 'type' => 'warehouse', 'pickup' => false])->assertOk()->assertJsonPath('data.is_main', true);
        $this->deleteJson("/api/shop/warehouses/{$main->id}")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_WAREHOUSE_MAIN');
        $this->assertShopLog('create', 'Created warehouse: Olomouc');

        $product = $this->goods(5, 3);
        $list = collect($this->getJson('/api/shop/warehouses?no_pagination=1')->assertOk()->json('data'))->pluck('pieces', 'name')->all();
        $this->assertSame(['Centrála' => 5, 'Olomouc' => 0, 'Prodejna Brno' => 3], $list);
        $this->deleteJson("/api/shop/warehouses/{$this->store->id}")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_WAREHOUSE_USED');
        $this->putJson('/api/shop/settings/kind', ['off' => ['warehouses'], 'vat_payer' => true])->assertStatus(422)->assertJsonPath('used.warehouses', 1);
        Stock::transfer($product->id, null, 3, $this->store->id, null);
        $this->deleteJson("/api/shop/warehouses/{$this->store->id}")->assertNoContent();
        $this->permanently("/api/shop/warehouses/{$this->store->id}", ['force_delete' => true])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_WAREHOUSE_HISTORY');
        $this->deleteJson("/api/shop/warehouses/{$id}")->assertNoContent();
        $this->permanently('/api/shop/warehouses/force-delete-all')->assertOk()->assertJsonPath('data.skipped_count', 1);
        $this->postJson("/api/shop/warehouses/{$this->store->id}/restore")->assertOk();

        $this->signIn($this->userWith(['view-eshop', 'shop-stock-view']));
        $this->getJson("/api/shop/warehouses/{$main->id}")->assertOk();
        $this->postJson('/api/shop/warehouses', ['name' => 'X1', 'type' => 'store', 'pickup' => false])->assertForbidden();
        // Off together with the stock.
        ShopSiteSetting::first()->update(['switched_off' => ['stock']]);
        $this->getJson('/api/shop/warehouses')->assertNotFound();
    }

    /**
     * @description Pieces in the places: a receipt and a write-off belong to one, a transfer moves them and the pieces for sale stay; the overview and the book show a place.
     * @input Receipt of 4 to the store; transfer of 3 back, of 9; a write-off in the store of more than is there; the overview of each place.
     * @output 5 + 4; 8 + 1; 422 with 1 available, nothing moved; 422; rows and movements only of the place.
     */
    public function test_stock_by_the_place(): void
    {
        [$mug, $other] = [$this->product(['name' => 'Mug', 'stock_quantity' => 5]), $this->product(['name' => 'Pen', 'stock_quantity' => 2])];
        $main = ShopWarehouse::main();
        $items = fn (int $pieces) => ['items' => [['product_id' => $mug->id, 'pieces' => $pieces]]];
        $this->postJson('/api/shop/stock/movements', ['reason' => 'receipt', 'warehouse_id' => $this->store->id] + $items(4))->assertCreated()->assertJsonPath('data.0.warehouse.name', 'Prodejna Brno');
        $this->assertSame([5, 4], $this->lies($mug));

        $this->postJson('/api/shop/stock/transfers', ['from' => $this->store->id, 'to' => $main->id, 'document' => 'T-1'] + $items(3))->assertCreated();
        $this->assertSame([[8, 1], 9], [$this->lies($mug), $mug->fresh()->stock_quantity]);
        $this->postJson('/api/shop/stock/transfers', ['from' => $this->store->id, 'to' => $main->id] + $items(9))->assertStatus(422)->assertJsonPath('available', 1);
        // More than there is altogether: still the pieces of the place, not the total.
        $this->postJson('/api/shop/stock/transfers', ['from' => $this->store->id, 'to' => $main->id] + $items(999))->assertStatus(422)->assertJsonPath('available', 1);
        $this->postJson('/api/shop/stock/transfers', ['from' => $main->id, 'to' => $main->id] + $items(1))->assertStatus(422)->assertJsonValidationErrors(['to']);
        $this->postJson('/api/shop/stock/movements', ['reason' => 'damage', 'note' => 'x', 'warehouse_id' => $this->store->id] + $items(2))->assertStatus(422);
        $this->assertSame([8, 1], $this->lies($mug));

        $rows = fn (string $query) => collect($this->getJson("/api/shop/stock?no_pagination=1{$query}")->assertOk()->json('data'))->pluck('available', 'product_name')->all();
        $this->assertSame(['Mug' => 9, 'Pen' => 2], $rows(''));
        $this->assertSame(['Mug' => 1], $rows("&warehouse_id={$this->store->id}"));
        $this->assertSame(['Mug' => 8, 'Pen' => 2], $rows("&warehouse_id={$main->id}"));
        $this->getJson("/api/shop/stock/item?product_id={$mug->id}")->assertOk()->assertJsonPath('data.places.0.available', 8)->assertJsonPath('data.places.1.available', 1);
        $reasons = array_column($this->getJson("/api/shop/stock/movements?warehouse_id={$this->store->id}")->assertOk()->json('data'), 'reason');
        $this->assertSame(['transfer', 'receipt'], $reasons);
        $this->assertSame(2, $other->fresh()->stock_quantity);
    }

    /**
     * @description The proposal: one place that has everything, the first one of them; otherwise the one with the most, then the rest.
     * @input Everything in both; only in the store; split; the same goods on two lines; a place already used; nobody has it.
     * @output main; store; store 3 + main 1; one place for both lines; the used one; what there is.
     */
    public function test_proposal(): void
    {
        $have = ['a' => [0 => 5, 7 => 5], 'b' => [0 => 1, 7 => 3]];
        $this->assertSame([[0 => 5], [0 => 1]], OrderSources::propose([5, 1], ['a', 'b'], $have));
        $this->assertSame([[7 => 5], [7 => 3]], OrderSources::propose([5, 3], ['a', 'b'], $have));
        $this->assertSame([[7 => 3, 0 => 1]], OrderSources::propose([4], ['b'], $have));
        $this->assertSame([[7 => 2], [7 => 1]], OrderSources::propose([2, 1], ['b', 'b'], $have));
        $this->assertSame([[7 => 1]], OrderSources::propose([1], ['a'], $have, [7]));
        $this->assertSame([[7 => 3, 0 => 1]], OrderSources::propose([9], ['b'], $have));
    }

    /**
     * @description An order takes the goods from one place when it can, otherwise from more; a cancellation and an edit give them back where they were.
     * @input Goods 5 / 3 and 1 / 4: an order of 2 + 3, its cancellation; an order of 7 pieces of the first, one line lowered to 2; deleted and restored.
     * @output From the store; back; 5 + 2, then the store part goes back first; back, set aside again.
     */
    public function test_order_takes_from_the_places(): void
    {
        [$mug, $pen] = [$this->goods(5, 3), $this->goods(1, 4)];
        $order = $this->ordered([[$mug, 2], [$pen, 3]]);
        $this->assertSame(['Prodejna Brno' => 5], $this->sources($order));
        $this->assertSame([[5, 1], [1, 1]], [$this->lies($mug), $this->lies($pen)]);
        $row = collect($this->getJson("/api/shop/stock?no_pagination=1&warehouse_id={$this->store->id}")->json('data'))->firstWhere('product_id', $mug->id);
        $this->assertSame([1, 2, 3], [$row['available'], $row['reserved'], $row['physical']]);
        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'cancel'])->assertOk()->assertJsonPath('data.sources', []);
        $this->assertSame([[5, 3], [1, 4]], [$this->lies($mug), $this->lies($pen)]);

        $order = $this->ordered([[$mug, 7]]);
        $this->assertSame(['Hlavní sklad' => 5, 'Prodejna Brno' => 2], $this->sources($order));
        $line = $order->items()->first();
        $this->putJson("/api/shop/orders/{$order->id}", ['items' => [['id' => $line->id, 'product_id' => $mug->id, 'quantity' => 4, 'unit_price' => 121]]])->assertOk();
        $this->assertSame([['Hlavní sklad' => 4], [1, 3]], [$this->sources($order), $this->lies($mug)]);
        $this->deleteJson("/api/shop/orders/{$order->id}")->assertNoContent();
        $this->assertSame([5, 3], $this->lies($mug));
        $this->postJson("/api/shop/orders/{$order->id}/restore")->assertOk();
        $this->assertSame([1, 3], $this->lies($mug));
    }

    /**
     * @description Goods from two places leave in two parcels; one place alone sends without parcels as before. A parcel taken back waits where it was.
     * @input 7 pieces from 5 / 3: the parcel of the store, taken back, everything at once; the state back to processing.
     * @output One parcel and the rest waits; both parcels with their places; everything waits in its place again.
     */
    public function test_parcels_from_more_places(): void
    {
        $mug = $this->goods(5, 3);
        $order = $this->ordered([[$mug, 7]]);
        $url = "/api/shop/orders/{$order->id}";
        $json = $this->postJson("{$url}/advance", ['step' => 'ship', 'warehouse_id' => $this->store->id, 'tracking_number' => 'B-1'])->assertOk()->assertJsonPath('data.partly_sent', true)->json('data');
        $this->assertSame([['Prodejna Brno', 2]], array_map(fn ($parcel) => [$parcel['warehouse']['name'], $parcel['items'][0]['quantity']], $json['shipments']));
        $this->assertSame(['Hlavní sklad' => 5], $this->sources($order));
        $this->postJson("{$url}/advance", ['step' => 'ship', 'warehouse_id' => $this->store->id])->assertStatus(422);

        $this->deleteJson("{$url}/shipments/{$json['shipments'][0]['id']}")->assertOk();
        $this->assertSame(['Hlavní sklad' => 5, 'Prodejna Brno' => 2], $this->sources($order));
        $json = $this->postJson("{$url}/advance", ['step' => 'ship'])->assertOk()->assertJsonPath('data.status', 'shipped')->json('data');
        $this->assertSame([['Hlavní sklad', 5], ['Prodejna Brno', 2]], array_map(fn ($parcel) => [$parcel['warehouse']['name'], $parcel['items'][0]['quantity']], $json['shipments']));

        $this->putJson($url, ['status' => 'processing', 'unusual_confirmed' => true])->assertOk();
        $this->assertSame([['Hlavní sklad' => 5, 'Prodejna Brno' => 2], [0, 1]], [$this->sources($order), $this->lies($mug)]);
    }

    /**
     * @description Goods that come back go where they were sent from, or where somebody says.
     * @input An order from the store sent at once: 1 piece back, 1 to the main warehouse; opened again.
     * @output Store +1; main +1; the returned pieces are set aside again.
     */
    public function test_return(): void
    {
        $mug = $this->goods(0, 3);
        $order = $this->ordered([[$mug, 3]]);
        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'ship'])->assertOk()->assertJsonPath('data.shipments', []);
        $line = $order->items()->value('id');
        $url = "/api/shop/orders/{$order->id}/return";
        $this->postJson($url, ['items' => [['id' => $line, 'restock' => 1, 'discard' => 0]]])->assertOk();
        $this->assertSame([0, 1], $this->lies($mug));
        $this->postJson($url, ['items' => [['id' => $line, 'restock' => 1, 'discard' => 0]], 'warehouse_id' => ShopWarehouse::main()->id])->assertOk();
        $this->assertSame([1, 1], $this->lies($mug));
        $this->putJson("/api/shop/orders/{$order->id}", ['status' => 'processing', 'unusual_confirmed' => true])->assertOk();
        $this->assertSame([0, 0], $this->lies($mug));
        $this->assertSame(3, array_sum($this->sources($order)));
    }

    /**
     * @description A stock-taking and a purchase order belong to a place.
     * @input A stock-taking of the store (one of the main one at the same time); 2 pieces found instead of 3; goods ordered for the store and received.
     * @output Only the goods of the store, expected 3; −1 in the store; +6 in the store; the second one of the same place 422.
     */
    public function test_stock_taking_and_purchases(): void
    {
        [$mug, $pen] = [$this->goods(5, 3, ['name' => 'Mug']), $this->product(['name' => 'Pen', 'stock_quantity' => 2])];
        $taking = $this->postJson('/api/shop/stocktakes', ['name' => 'Brno', 'warehouse_id' => $this->store->id])->assertCreated()->assertJsonPath('data.warehouse.name', 'Prodejna Brno')->json('data');
        $this->assertSame(['Mug'], array_column($taking['items'], 'product_name'));
        $this->postJson('/api/shop/stocktakes', ['name' => 'Brno 2', 'warehouse_id' => $this->store->id])->assertStatus(422);
        $this->assertCount(2, $this->postJson('/api/shop/stocktakes', ['name' => 'Main'])->assertCreated()->json('data.items'));
        $this->putJson("/api/shop/stocktakes/{$taking['id']}/items/{$taking['items'][0]['id']}", ['counted' => 2])->assertOk()->assertJsonPath('data.expected', 3);
        $this->postJson("/api/shop/stocktakes/{$taking['id']}/close")->assertOk();
        $this->assertSame([5, 2], $this->lies($mug));

        $supplier = $this->supplier();
        $order = $this->postJson('/api/shop/purchase-orders', ['supplier_id' => $supplier->id, 'warehouse_id' => $this->store->id, 'ordered' => true, 'items' => [['product_id' => $pen->id, 'quantity' => 6]]])
            ->assertCreated()->assertJsonPath('data.warehouse.address', 'Lipová 1, Brno')->json('data');
        $this->deleteJson("/api/shop/warehouses/{$this->store->id}")->assertStatus(422);
        $this->postJson("/api/shop/purchase-orders/{$order['id']}/receive", ['items' => [['id' => $order['items'][0]['id'], 'pieces' => 6]]])->assertOk();
        $this->assertSame([2, 6], $this->lies($pen));
    }

    /**
     * @description A deleted variant takes its pieces out of all places and gives them back there.
     * @input A variant with 4 pieces in the main warehouse and 2 in the store, deleted and restored.
     * @output Nothing anywhere; 4 and 2 again.
     */
    public function test_deleted_variant(): void
    {
        $variant = $this->variant($this->product(), ['stock_quantity' => 4]);
        Stock::change($variant->product_id, $variant->id, 2, 'receipt', ['warehouse_id' => $this->store->id]);
        Stock::deleteVariant($variant->fresh());
        $this->assertSame([0, 0], array_values(StockPlaces::of($variant->product_id, $variant->id, 0)));
        Stock::restoreVariant($variant->fresh());
        $this->assertSame([4, 2], array_values(StockPlaces::of($variant->product_id, $variant->id, (int) $variant->fresh()->stock_quantity)));
    }

    /**
     * @description Closing a place never opens the others to its staff.
     * @input An account that works only in the store; then also in another one.
     * @output SHOP_WAREHOUSE_STAFF; closed.
     */
    public function test_the_only_place_of_an_account_stays(): void
    {
        $clerk = $this->userWith(['view-eshop']);
        $this->store->users()->attach($clerk->id);
        $this->deleteJson("/api/shop/warehouses/{$this->store->id}")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_WAREHOUSE_STAFF');
        ShopWarehouse::create(['name' => 'Ostrava', 'type' => 'store'])->users()->attach($clerk->id);
        $this->deleteJson("/api/shop/warehouses/{$this->store->id}")->assertNoContent();
    }

    /**
     * @description Pieces changed in the form or in the table of the goods by an account of the store belong to the store.
     * @input 5 pieces in the main warehouse and 3 in the store; +2, −4 and −9 in the form, −1 in a table; new goods with 6 pieces.
     * @output The main warehouse keeps 5; more than the store has is refused; the new goods lie in the store.
     */
    public function test_staff_change_only_their_place(): void
    {
        Storage::fake('local');
        $product = $this->goods(5, 3, ['sku' => 'H-1']);
        $clerk = $this->userWith(['view-eshop', 'shop-products-view', 'shop-products-update', 'shop-products-create']);
        $this->store->users()->attach($clerk->id);
        $this->signIn($clerk);
        $change = fn (int $pieces) => $this->putJson("/api/shop/products/{$product->id}", ['name' => $product->name, 'category_id' => $product->category_id, 'stock_change' => $pieces, 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 121]]);
        $change(2)->assertOk();
        $change(-4)->assertOk();
        $change(-9)->assertStatus(422);
        $this->assertSame([5, 1], $this->lies($product->refresh()));

        $csv = "SKU;Název;Cena EUR;DPH %;Kusy\nH-1;;;;5\nN-1;Nový;10;21;6\n";
        $token = $this->post('/api/shop/products/import', ['file' => UploadedFile::fake()->createWithContent('zbozi.csv', $csv)], ['Accept' => 'application/json'])->assertOk()->json('data.import_token');
        $this->postJson('/api/shop/products/import/commit', ['import_token' => $token])->assertOk()->assertJsonPath('data', ['created' => 1, 'updated' => 1, 'skipped' => 0]);
        $this->assertSame([5, 0], $this->lies($product->refresh()));
        $this->assertSame([0, 6], $this->lies(ShopProduct::where('sku', 'N-1')->first()));
    }

    /**
     * @description An account of the store with the right to move goods between all places; without it only from the store.
     * @input Goods of the main warehouse; the account without the right, with it, and with it alone (no right to change the stock); a receipt of goods the store has never had.
     * @output 422 and an empty offer; moved, the goods and all places are seen; a receipt is refused; the goods are offered for the receipt.
     */
    public function test_moving_between_all_places(): void
    {
        $mug = $this->goods(5, 0, ['name' => 'Hrnek', 'sku' => 'H-1']);
        $main = ShopWarehouse::main()->id;
        $move = ['from' => $main, 'to' => $this->store->id, 'items' => [['product_id' => $mug->id, 'pieces' => 2]]];
        $offered = fn (string $purpose, int $place) => array_column($this->getJson("/api/shop/stock?purpose={$purpose}&warehouse_id={$place}&search=hrnek")->assertOk()->json('data'), 'available');
        $as = function (array $permissions): void {
            $clerk = $this->userWith(['view-eshop', 'shop-stock-view', ...$permissions]);
            $this->store->users()->attach($clerk->id);
            $this->signIn($clerk);
        };

        $as(['shop-stock-update']);
        $this->postJson('/api/shop/stock/transfers', $move)->assertStatus(422)->assertJsonValidationErrors(['from']);
        $this->assertSame([[], [0]], [$offered('transfer', $main), $offered('receipt', $this->store->id)]);
        $this->getJson("/api/shop/stock/item?product_id={$mug->id}")->assertOk()->assertJsonCount(1, 'data.places');

        $as(['shop-stock-transfers']);
        $this->assertSame([5], $offered('transfer', $main));
        $this->postJson('/api/shop/stock/transfers', $move)->assertCreated();
        $this->assertSame([3, 2], $this->lies($mug));
        $this->getJson("/api/shop/stock/item?product_id={$mug->id}")->assertOk()->assertJsonCount(2, 'data.places');
        $this->postJson('/api/shop/stock/movements', ['reason' => 'receipt', 'warehouse_id' => $this->store->id, 'items' => [['product_id' => $mug->id, 'pieces' => 1]]])->assertForbidden();

        $as([]);
        $this->postJson('/api/shop/stock/transfers', $move)->assertForbidden();
    }
}
