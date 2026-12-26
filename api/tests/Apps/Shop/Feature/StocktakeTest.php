<?php

/**
 * @file StocktakeTest.php
 * @path api/tests/Apps/Shop/Feature/StocktakeTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the stock-taking: the chosen goods, counting while goods are being sold, writing the
 *   differences, refusals and permissions.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Support\Stock;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/stocktakes.
 */
class StocktakeTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description Starts a stock-taking.
     * @param array<string, mixed> $body Choice of the goods.
     * @return array<string, mixed> Its JSON.
     */
    private function start(array $body = []): array
    {
        return $this->postJson('/api/shop/stocktakes', $body + ['name' => 'Year end'])->assertCreated()->json('data');
    }

    /**
     * @description Stores the found pieces of an item.
     * @param array<string, mixed> $stocktake Stock-taking.
     * @param int $index Index of the item.
     * @param int|null $counted Found pieces.
     * @return \Illuminate\Testing\TestResponse
     */
    private function found(array $stocktake, int $index, ?int $counted)
    {
        return $this->putJson("/api/shop/stocktakes/{$stocktake['id']}/items/{$stocktake['items'][$index]['id']}", ['counted' => $counted]);
    }

    /**
     * @description The whole course: the expected pieces (with the ones of orders on site) are taken when an item is counted
     *   and shown only then; a sale after the counting does not make a difference; closing writes the differences,
     *   goods that were not counted stay.
     * @input Lamp 10 (2 more in an order), Mug 5, Shirt variant 4, inactive Old; found Lamp 11, Mug 7, Shirt not counted; 3 lamps sold after.
     * @output 3 items without expected; Lamp expected 12, −1; Mug +2; progress 2 / 3, 2 differences; Lamp 10 − 3 − 1 = 6, Mug 7, variant 4;
     *   movements inventory with the name; closed, not to be counted or closed again; log.
     */
    public function test_counting_and_closing(): void
    {
        $this->signIn($this->userWith(['shop-stock-view', 'shop-stock-update']));
        $lamp = $this->product(['name' => 'Lamp', 'stock_quantity' => 10]);
        $this->order(null, ['status' => 'confirmed'], [[$lamp, 2]]);
        $mug = $this->product(['name' => 'Mug', 'stock_quantity' => 5]);
        $shirt = $this->product(['name' => 'Shirt']);
        $variant = $this->variant($shirt, ['variant_name' => 'M', 'stock_quantity' => 4]);
        $this->product(['name' => 'Old', 'is_active' => false]);

        $stocktake = $this->start();
        $this->assertSame([['Lamp', null, null], ['Mug', null, null], ['Shirt', 'M', null]], array_map(fn ($i) => [$i['product_name'], $i['variant_name'], $i['expected']], $stocktake['items']));
        $this->found($stocktake, 0, 11)->assertOk()->assertJsonPath('data.expected', 12)->assertJsonPath('data.difference', -1);
        $this->found($stocktake, 1, 7)->assertOk()->assertJsonPath('data.difference', 2);
        $this->found($stocktake, 2, 1)->assertOk();
        $this->found($stocktake, 2, null)->assertOk()->assertJsonPath('data.expected', null)->assertJsonPath('data.difference', null);
        Stock::change($lamp->id, null, -3, ShopStockMovement::ORDER);
        $this->found($stocktake, 0, 11)->assertJsonPath('data.expected', 12);
        $this->getJson('/api/shop/stocktakes')->assertOk()->assertJsonPath('data.0.items_count', 3)->assertJsonPath('data.0.counted_count', 2)->assertJsonPath('data.0.difference_count', 2);

        $this->postJson("/api/shop/stocktakes/{$stocktake['id']}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame([6, 7, 4], [$lamp->fresh()->stock_quantity, $mug->fresh()->stock_quantity, $variant->fresh()->stock_quantity]);
        $this->assertSame([[-1, 'Year end'], [2, 'Year end']], ShopStockMovement::where('reason', 'inventory')->orderBy('id')->get()->map(fn ($m) => [$m->pieces, $m->document])->all());
        $this->assertShopLog('update', 'Closed stock-taking Year end');
        $this->found($stocktake, 0, 5)->assertStatus(422);
        $this->postJson("/api/shop/stocktakes/{$stocktake['id']}/close")->assertStatus(422);
        $this->assertSame(6, $lamp->fresh()->stock_quantity);
    }

    /**
     * @description Closing is refused as a whole with the goods whose missing pieces are promised to customers.
     * @input Lamp 1 for sale + 3 in an order, found 2; Mug 5, found 6.
     * @output 422 SHOP_STOCKTAKE_RESERVED with Lamp missing 2 of 1; Mug still 5, the stock-taking open.
     */
    public function test_missing_pieces_of_orders(): void
    {
        $this->signIn($this->userWith(['shop-stock-view', 'shop-stock-update']));
        $lamp = $this->product(['name' => 'Lamp', 'stock_quantity' => 1]);
        $this->order(null, [], [[$lamp, 3]]);
        $mug = $this->product(['name' => 'Mug', 'stock_quantity' => 5]);
        $stocktake = $this->start();
        $this->found($stocktake, 0, 2)->assertOk();
        $this->found($stocktake, 1, 6)->assertOk();
        $this->postJson("/api/shop/stocktakes/{$stocktake['id']}/close")->assertStatus(422)->assertJsonPath('error_code', 'SHOP_STOCKTAKE_RESERVED')
            ->assertJsonPath('items', [['item' => 'Lamp', 'missing' => 2, 'available' => 1]]);
        $this->assertSame([5, 'open'], [$mug->fresh()->stock_quantity, $this->getJson("/api/shop/stocktakes/{$stocktake['id']}")->json('data.status')]);
    }

    /**
     * @description Goods are chosen by the category or the supplier; one stock-taking at a time; a canceled one changes nothing.
     * @input Products of two suppliers, an inactive one; start by the supplier, a second one; close without counting; cancel; start with inactive goods;
     *   unknown category; item of another stock-taking; negative count; view permission only.
     * @output 1 item; 422; 422; canceled, stock the same; 3 items; 422; 404; 422; 403.
     */
    public function test_choice_and_refusals(): void
    {
        $this->signIn($this->userWith(['shop-stock-view', 'shop-stock-update']));
        $supplier = $this->supplier(['name' => 'S1']);
        $a = $this->product(['name' => 'A', 'supplier_id' => $supplier->id, 'stock_quantity' => 3]);
        $this->product(['name' => 'B']);
        $this->product(['name' => 'C', 'is_active' => false]);

        $first = $this->start(['supplier_id' => $supplier->id]);
        $this->assertSame(['A'], array_column($first['items'], 'product_name'));
        $this->postJson('/api/shop/stocktakes', ['name' => 'Second'])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->postJson("/api/shop/stocktakes/{$first['id']}/close")->assertStatus(422);
        $this->found($first, 0, 1)->assertOk();
        $this->postJson("/api/shop/stocktakes/{$first['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'canceled');
        $this->assertSame(3, $a->fresh()->stock_quantity);

        $all = $this->start(['include_inactive' => true]);
        $this->assertCount(3, $all['items']);
        $this->postJson('/api/shop/stocktakes', ['name' => 'X', 'category_id' => 999])->assertStatus(422);
        $this->putJson("/api/shop/stocktakes/{$all['id']}/items/{$first['items'][0]['id']}", ['counted' => 1])->assertNotFound();
        $this->found($all, 0, -1)->assertStatus(422);

        $this->signIn($this->userWith(['shop-stock-view']));
        $this->getJson("/api/shop/stocktakes/{$all['id']}")->assertOk();
        $this->found($all, 0, 1)->assertStatus(403);
        $this->postJson("/api/shop/stocktakes/{$all['id']}/close")->assertStatus(403);
    }
}
