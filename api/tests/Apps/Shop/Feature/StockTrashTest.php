<?php

/**
 * @file StockTrashTest.php
 * @path tests/Apps/Shop/Feature/StockTrashTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the stock around the trash and the categories: pieces of orders whose goods are in the trash, deleted and
 *   restored variants, codes of restored goods, and a parent category with the goods under it.
 * @dependencies ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopStockMovement;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description Stock::change(), deleteVariant(), restoreVariant(), Ean::release(), ShopProduct::inCategory().
 */
class StockTrashTest extends TestCase
{
    use ShopFixtures;

    /** @description A person who takes care of the goods, the stock and the orders. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn($this->userWith(['shop-orders-view', 'shop-orders-update', 'shop-products-view', 'shop-products-update', 'shop-products-delete', 'shop-stock-view', 'shop-stock-update']));
    }

    /**
     * @description Pieces of a canceled order come back also to goods in the trash.
     * @input An order for 2 pieces of a product and 1 of a variant; both products in the trash; the order canceled.
     * @output 5 and 4 pieces, a movement for each; the same after the restoration.
     */
    public function test_pieces_of_goods_in_the_trash(): void
    {
        $mug = $this->product(['stock_quantity' => 3]);
        $shirt = $this->product(['stock_quantity' => 3]);
        $red = $this->variant($shirt, ['stock_quantity' => 3]);
        $order = $this->order(null, [], [[$mug, 2], [$shirt, 1, $red]]);
        $mug->delete();
        $shirt->delete();

        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'cancel'])->assertOk();
        $this->assertSame([5, 4], [$mug->fresh()->stock_quantity, $red->fresh()->stock_quantity]);
        $this->assertSame([[2, 5], [1, 4]], ShopStockMovement::where('reason', 'release')->orderBy('id')->get()->map(fn ($row) => [$row->pieces, $row->stock_after])->all());
        $this->postJson("/api/shop/products/{$shirt->id}/restore")->assertOk()->assertJsonPath('data.stock_quantity', 4);
    }

    /**
     * @description A deleted variant takes its pieces out of the book and brings them back; what came back meanwhile is not lost.
     * @input A variant with 3 pieces and one in an order: deleted, the order canceled, restored, deleted and restored again.
     * @output removed −3, release +1, restored +3 = 4; the product follows; the second time −4, +4.
     */
    public function test_deleted_and_restored_variant(): void
    {
        $shirt = $this->product();
        $red = $this->variant($shirt, ['stock_quantity' => 3]);
        $this->variant($shirt, ['variant_name' => 'Blue', 'sku_variant' => 'B', 'stock_quantity' => 2]);
        $order = $this->order(null, [], [[$shirt, 1, $red]]);
        $delete = fn () => $this->putJson("/api/shop/products/{$shirt->id}", ['name' => 'Shirt', 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 121], 'delete_variants' => [$red->id]])->assertOk();
        $restore = fn () => $this->postJson("/api/shop/products/{$shirt->id}/variants/{$red->id}/restore")->assertOk();

        $delete()->assertJsonPath('data.stock_quantity', 2);
        $this->postJson("/api/shop/orders/{$order->id}/advance", ['step' => 'cancel'])->assertOk();
        $restore()->assertJsonPath('data.stock_quantity', 4);
        $this->assertSame(6, $shirt->fresh()->stock_quantity);
        $delete();
        $restore()->assertJsonPath('data.stock_quantity', 4);
        $this->assertSame([['removed', -3], ['release', 1], ['restored', 3], ['removed', -4], ['restored', 4]],
            ShopStockMovement::orderBy('id')->get()->map(fn ($row) => [$row->reason, $row->pieces])->all());
    }

    /**
     * @description A code read by a scanner belongs to one item: restored goods lose a code that other goods have got meanwhile.
     * @input A product and a variant with codes in the trash; the codes given to other goods; both restored; a variant whose code its sister has now.
     * @output The restored ones without the code and the answer names it; others keep theirs; without a conflict nothing changes.
     */
    public function test_codes_of_restored_goods(): void
    {
        [$a, $b] = ['4006381333931', '8594001022014'];
        $mug = $this->product(['ean' => $a]);
        $shirt = $this->product();
        $red = $this->variant($shirt, ['ean' => $b]);
        $mug->delete();
        $shirt->delete();
        $other = $this->product(['ean' => $a]);
        $this->postJson("/api/shop/products/{$mug->id}/restore")->assertOk()->assertJsonPath('data.ean', null)->assertJsonPath('data.ean_removed', [$a]);
        $this->postJson("/api/shop/products/{$shirt->id}/restore")->assertOk()->assertJsonPath('data.ean_removed', []);
        $this->assertSame([$a, $b], [$other->fresh()->ean, $red->fresh()->ean]);

        $this->putJson("/api/shop/products/{$shirt->id}", ['name' => 'Shirt', 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => 121], 'delete_variants' => [$red->id]])->assertOk();
        $blue = $this->variant($shirt, ['variant_name' => 'Blue', 'sku_variant' => 'B', 'ean' => $b]);
        $this->postJson("/api/shop/products/{$shirt->id}/variants/{$red->id}/restore")->assertOk()->assertJsonPath('data.ean', null)->assertJsonPath('data.ean_removed', [$b]);
        $this->assertSame($b, $blue->fresh()->ean);
    }

    /**
     * @description A parent category stands for everything under it, in the list of the products and in a stock-taking.
     * @input Clothes > Shirts > Kids; a product in Kids; the filter and a stock-taking of Clothes; an unrelated category.
     * @output The product in both; nothing for the other category.
     */
    public function test_parent_category(): void
    {
        $clothes = $this->category(['name' => 'Clothes', 'slug' => 'clothes']);
        $shirts = $this->category(['name' => 'Shirts', 'slug' => 'shirts', 'parent_id' => $clothes->id]);
        $kids = $this->category(['name' => 'Kids', 'slug' => 'kids', 'parent_id' => $shirts->id]);
        $other = $this->category(['name' => 'Mugs', 'slug' => 'mugs']);
        $shirt = $this->product(['category_id' => $kids->id]);
        $shirt->syncCategories([$kids->id], $kids->id);

        $ids = fn (int $category) => array_column($this->getJson("/api/shop/products?category_id={$category}")->assertOk()->json('data'), 'id');
        $this->assertSame([[$shirt->id], []], [$ids($clothes->id), $ids($other->id)]);
        $this->postJson('/api/shop/stocktakes', ['name' => 'Mugs', 'category_id' => $other->id])->assertStatus(422);
        $this->postJson('/api/shop/stocktakes', ['name' => 'Clothes', 'category_id' => $clothes->id])->assertCreated();
        $this->assertDatabaseHas('shop_stocktake_items', ['product_id' => $shirt->id]);
    }
}
