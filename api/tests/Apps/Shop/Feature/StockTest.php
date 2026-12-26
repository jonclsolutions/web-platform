<?php

/**
 * @file StockTest.php
 * @path api/tests/Apps/Shop/Feature/StockTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the stock: every change is in the book of movements, the overview (for sale, set
 *   aside, in the warehouse), receipts, corrections, write-offs, low stock of a variant and the migration.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures, Tests\Support\CommonFixtures (captcha).
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopStockMovement;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description The sum of the movements of an item is always its stock.
 */
class StockTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description Movements of an item, the oldest first.
     * @param int $productId Product id.
     * @param int|null $variantId Variant id.
     * @return array<int, array{0: string, 1: int, 2: int}> [reason, pieces, stock after].
     */
    private function book(int $productId, ?int $variantId = null): array
    {
        return ShopStockMovement::where('product_id', $productId)->where('variant_id', $variantId)->orderBy('id')->get()
            ->map(fn (ShopStockMovement $m) => [$m->reason, $m->pieces, $m->stock_after])->all();
    }

    /**
     * @description A new product and new variants write their first pieces; the form of the product a correction; the
     *   first variant takes the own pieces of the product out of the book.
     * @input POST product with 5 pcs; PUT stock_change −2; PUT with a new variant with 4 pcs and the level 2.
     * @output opening +5; correction −2 (after 3); split −3, variant opening +4; stock of the product 4; author = the admin.
     */
    public function test_product_form(): void
    {
        $this->signIn($this->userWith(['shop-products-view', 'shop-products-create', 'shop-products-update']));
        $price = ['vat_rate' => 21, 'price_eur_without_vat' => 100, 'price_eur_with_vat' => 121];
        $id = $this->postJson('/api/shop/products', ['name' => 'Mug', 'sku' => 'MUG', 'stock_quantity' => 5, 'prices' => $price])->assertCreated()->assertJsonPath('data.stock_quantity', 5)->json('data.id');
        $this->assertSame([['opening', 5, 5]], $this->book($id));

        $put = fn (array $body) => $this->putJson("/api/shop/products/{$id}", $body + ['name' => 'Mug', 'sku' => 'MUG', 'prices' => $price])->assertOk();
        $put(['stock_change' => -2]);
        $variant = $put(['variants' => [['variant_name' => 'Blue', 'stock_quantity' => 4, 'stock_warning_level' => 2, 'prices' => $price]]])->assertJsonPath('data.stock_quantity', 4)
            ->assertJsonPath('data.variants.0.stock_warning_level', 2)->json('data.variants.0.id');
        $this->assertSame([['opening', 5, 5], ['correction', -2, 3], ['split', -3, 0]], $this->book($id));
        $this->assertSame([['opening', 4, 4]], $this->book($id, $variant));
        $movement = ShopStockMovement::where('variant_id', $variant)->first();
        $this->assertSame(['Mug', 'Blue', 'MUG', 'user'], [$movement->product_name, $movement->variant_name, $movement->sku, $movement->created_by_type]);
    }

    /**
     * @description An order sets the pieces aside, its cancellation releases them, both with the number of the order;
     *   the pieces stay in the warehouse until the goods leave.
     * @input Checkout of 3 of 10; overview; order shipped; canceled another one.
     * @output order −3 with order_id; for sale 7, set aside 3, in the warehouse 10; shipped: 7 / 0 / 7; released +2.
     */
    public function test_orders(): void
    {
        Mail::fake();
        $this->fakeCaptcha();
        $product = $this->product(['name' => 'Mug', 'stock_quantity' => 10]);
        $id = $this->postJson('/api/shop/checkout/create-order', [
            'email' => 'jan@example.com', 'first_name' => 'Jan', 'last_name' => 'Novak', 'phone' => '777111222', 'address' => 'Main 1', 'city' => 'Praha', 'postal_code' => '11000',
            'country' => 'CZ', 'items' => [['product_id' => $product->id, 'quantity' => 3]], 'terms_accepted' => true, 'total_amount' => 368,
            'shipping_method_id' => $this->shippingMethod()->id, 'payment_method_id' => $this->paymentMethod()->id,
        ] + $this->captcha())->assertCreated()->json('data.id');
        $this->assertSame([['order', -3, 7]], $this->book($product->id));
        $this->assertSame([$id, 'public'], [ShopStockMovement::first()->order_id, ShopStockMovement::first()->created_by_type]);

        $this->signIn($this->userWith(['view-eshop', 'shop-stock-view', 'shop-orders-view', 'shop-orders-update']));
        $numbers = fn () => array_intersect_key($this->getJson('/api/shop/stock')->assertOk()->json('data.0'), array_flip(['available', 'reserved', 'physical']));
        $this->assertSame(['available' => 7, 'reserved' => 3, 'physical' => 10], $numbers());
        $this->getJson("/api/shop/stock/item?product_id={$product->id}")->assertOk()->assertJsonPath('data.movements.0.order_number', ShopOrder::find($id)->order_number)
            ->assertJsonPath('data.movements.0.created_by_type', 'public')->assertJsonPath('data.movements.0.created_by_label', 'public');
        $this->putJson("/api/shop/orders/{$id}", ['status' => 'shipped', 'unusual_confirmed' => true])->assertOk();
        $this->assertSame(['available' => 7, 'reserved' => 0, 'physical' => 7], $numbers());

        $other = $this->order(null, ['status' => 'pending'], [[$product, 2]]);
        $this->putJson("/api/shop/orders/{$other->id}", ['status' => 'canceled', 'unusual_confirmed' => true])->assertOk();
        $this->assertSame(['release', 2, 9], $this->book($product->id)[1]);
    }

    /**
     * @description Goods are received by one document with their purchase price, corrected with a note and written off;
     *   nothing is stored when one of the items cannot be.
     * @input receipt of 5 pcs of a product (cost 40, saved to the product) and 2 of a variant; correction −1; damage 2; damage 100; receipt with
     *   −1 pcs, of a product with variants without a variant, correction without a note, reason order; no permission.
     * @output movements with the document and the cost, cost price 40; stock; 422 SHOP_OUT_OF_STOCK, nothing changed; 422 ×4; 403.
     */
    public function test_movements_by_hand(): void
    {
        $a = $this->product(['name' => 'A', 'stock_quantity' => 1]);
        $b = $this->product(['name' => 'B']);
        $v = $this->variant($b, ['variant_name' => 'V', 'stock_quantity' => 3]);
        $post = fn (array $body) => $this->postJson('/api/shop/stock/movements', $body);
        $line = fn (int $pieces, array $more = []) => [['product_id' => $a->id, 'pieces' => $pieces] + $more];

        $this->signIn($this->userWith(['shop-stock-view']));
        $post(['reason' => 'receipt', 'items' => $line(1)])->assertStatus(403);
        $this->signIn($this->userWith(['shop-stock-view', 'shop-stock-update', 'shop-costs-view']));
        $post(['reason' => 'receipt', 'document' => 'DL 12', 'update_cost' => true, 'items' => [['product_id' => $b->id, 'variant_id' => $v->id, 'pieces' => 2], ['product_id' => $a->id, 'pieces' => 5, 'unit_cost' => 40]]])
            ->assertCreated()->assertJsonCount(2, 'data');
        $this->assertSame([6, 5, 5], [$a->fresh()->stock_quantity, $v->fresh()->stock_quantity, $b->fresh()->stock_quantity]);
        $receipt = ShopStockMovement::where('product_id', $a->id)->first();
        $this->assertSame(['receipt', 5, 6, 'DL 12', 40.0], [$receipt->reason, $receipt->pieces, $receipt->stock_after, $receipt->document, $receipt->unit_cost]);
        $this->assertEquals([40, 60], [$a->prices()->first()->cost_price_eur, $b->prices()->whereNull('variant_id')->first()->cost_price_eur]);
        $this->assertShopLog('create', 'Stock movement (receipt): 2 items, 7 pcs.');

        $post(['reason' => 'correction', 'note' => 'Counted', 'items' => $line(-1)])->assertCreated();
        $post(['reason' => 'damage', 'note' => 'Broken', 'items' => $line(2)])->assertCreated()->assertJsonPath('data.0.pieces', -2);
        $this->assertSame(3, $a->fresh()->stock_quantity);

        $count = ShopStockMovement::count();
        $post(['reason' => 'damage', 'note' => 'x', 'items' => [...$line(1), ['product_id' => $b->id, 'variant_id' => $v->id, 'pieces' => 100]]])->assertStatus(422)->assertJsonPath('error_code', 'SHOP_OUT_OF_STOCK');
        $post(['reason' => 'receipt', 'items' => $line(-1)])->assertStatus(422)->assertJsonValidationErrors(['items.0.pieces']);
        $post(['reason' => 'receipt', 'items' => [['product_id' => $b->id, 'pieces' => 1]]])->assertStatus(422)->assertJsonValidationErrors(['items.0.product_id']);
        $post(['reason' => 'correction', 'items' => $line(1)])->assertStatus(422)->assertJsonValidationErrors(['note']);
        $post(['reason' => 'order', 'note' => 'x', 'items' => $line(1)])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->assertSame([$count, 3], [ShopStockMovement::count(), $a->fresh()->stock_quantity]);
    }

    /**
     * @description The overview is searched, filtered and sorted; low stock are the goods at their level, a variant without
     *   its own level only when it is sold out, inactive goods never; the same products are low on the product page.
     * @input Lamp 50 pcs (level 10), Mug 3 (level 5), Shirt with S 0 / M 20 / L 4 (own level 4), Old 0 inactive.
     * @output 6 rows; low: Mug, Shirt S, Shirt L; search "Shirt" 3; available > 10: Lamp, Shirt M; products low_stock: Mug, Shirt; the book by the reason.
     */
    public function test_overview_and_low_stock(): void
    {
        $this->product(['name' => 'Lamp', 'stock_quantity' => 50, 'stock_warning_level' => 10, 'sku' => 'LA-1', 'ean' => '0012345678905']);
        $this->product(['name' => 'Mug', 'stock_quantity' => 3, 'stock_warning_level' => 5]);
        $shirt = $this->product(['name' => 'Shirt', 'stock_warning_level' => 5]);
        foreach (['S' => [0, null], 'M' => [20, null], 'L' => [4, 4]] as $name => [$stock, $level]) {
            $this->variant($shirt, ['variant_name' => $name, 'stock_quantity' => $stock, 'stock_warning_level' => $level]);
        }
        $this->product(['name' => 'Old', 'stock_quantity' => 0, 'is_active' => false]);
        $this->signIn($this->userWith(['shop-stock-view', 'shop-stock-update', 'shop-products-view']));
        $names = fn (string $query) => array_map(fn (array $row) => trim("{$row['product_name']} {$row['variant_name']}"), $this->getJson("/api/shop/stock?{$query}")->assertOk()->json('data'));

        $this->assertSame(['Lamp', 'Mug', 'Old', 'Shirt S', 'Shirt M', 'Shirt L'], $names(''));
        $this->assertSame(['Mug', 'Shirt S', 'Shirt L'], $names('preset=low_stock'));
        $this->assertCount(3, $names('search=Shirt&no_pagination=true'));
        $this->assertSame(['Shirt M'], $names('search=M+shirt'));
        // A scanner: the EAN with or without the zeros in front, the SKU in any case, nothing for a part of them.
        $this->assertSame([['Lamp'], ['Lamp'], ['Lamp'], []], [$names('code=0012345678905'), $names('code=12345678905'), $names('code=la-1'), $names('code=LA')]);
        $this->assertSame(['Lamp', 'Shirt M'], $names('sort_by=available&sort_direction=desc&conditions=' . urlencode(json_encode([['f' => 'available', 'o' => 'gt', 'v' => '10']]))));
        $this->assertSame(['Mug', 'Shirt'], $this->sorted(array_column($this->getJson('/api/shop/products?preset=low_stock')->json('data'), 'name')));

        $this->postJson('/api/shop/stock/movements', ['reason' => 'receipt', 'items' => [['product_id' => $shirt->id, 'variant_id' => $shirt->variants[0]->id, 'pieces' => 1]]])->assertCreated();
        $this->assertSame(1, $this->getJson('/api/shop/stock/movements?conditions=' . urlencode(json_encode([['f' => 'reason', 'o' => 'eq', 'v' => 'receipt']])))->assertOk()->json('meta.total'));
        $this->assertSame(0, $this->getJson('/api/shop/stock/movements?search=Lamp')->json('meta.total'));
        $this->getJson("/api/shop/stock/item?product_id={$shirt->id}")->assertNotFound();
    }

    /**
     * @param array<int, string> $names Names.
     * @return array<int, string> Sorted.
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * @description The migration opens the book with the present stock: variants and products without them, never the sum of a product.
     * @input Product with 7, product with a variant of 4, sold out one; down() + up().
     * @output two opening movements 7 and 4 by the system.
     */
    public function test_opening_movements(): void
    {
        $a = $this->product(['stock_quantity' => 7]);
        $b = $this->product(['stock_quantity' => 4]);
        $v = $this->variant($b, ['stock_quantity' => 4]);
        $this->product(['stock_quantity' => 0]);
        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_24_000006_shop_stock_movements.php');
        $migration->down();
        $migration->up();
        $this->assertSame([[['opening', 7, 7]], [['opening', 4, 4]], [], 2], [$this->book($a->id), $this->book($b->id, $v->id), $this->book($b->id), ShopStockMovement::count()]);
        $this->assertSame('system', ShopStockMovement::first()->created_by_type);
        $this->assertSame(7, ShopProduct::find($a->id)->stock_quantity);
    }
}
