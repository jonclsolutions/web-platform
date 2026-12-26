<?php

/**
 * @file tests/Apps/Shop/Feature/SensitivePermissionsTest.php
 * @path Feature tests of the permissions for what cannot be taken back (deleting for good, emptying the trash, erasing personal data) and for the purchase prices.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description ShopSchema, ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopStockMovement;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description Middleware GuardPermanentDeletion, PurchasePrices.
 */
class SensitivePermissionsTest extends TestCase
{
    use ShopFixtures;

    /** @description Permissions of the records without the one for deleting for good. */
    private const ALL = ['shop-products-view', 'shop-products-update', 'shop-products-delete', 'shop-suppliers-delete', 'shop-customers-delete'];

    /**
     * @description Moving to the trash and back needs only the permission of the record; deleting for good also the own permission and the
     *   password for that one request.
     * @input Without the permission: trash, restore, for good, empty, bulk, erase. With it: for good without a password, with the password of another
     *   record, with the right one, once more.
     * @output 204, 200, 403 ×4 and the record still there; PASSWORD_CONFIRMATION_REQUIRED with the scope ×2, 204, required again.
     */
    public function test_deleting_for_good(): void
    {
        [$a, $b] = [$this->product(['name' => 'A']), $this->product(['name' => 'B'])];
        $customer = $this->customer();
        $supplier = $this->supplier();
        $url = "/api/shop/products/{$a->id}";

        $this->signIn($this->userWith(self::ALL));
        $this->deleteJson($url)->assertNoContent();
        $this->postJson("{$url}/restore")->assertOk();
        $this->deleteJson("{$url}?force_delete=1")->assertForbidden()->assertJsonMissingPath('error_code');
        $this->deleteJson('/api/shop/products/force-delete-all')->assertForbidden();
        $this->postJson('/api/shop/suppliers/bulk-delete', ['ids' => [$supplier->id], 'force_delete' => true])->assertForbidden();
        $this->postJson("/api/shop/customers/{$customer->id}/anonymize")->assertForbidden();
        $this->assertNotNull($a->fresh());
        $this->assertSame('eva@example.com', $customer->fresh()->email);

        $this->signIn($this->userWith([...self::ALL, 'shop-delete-permanently']));
        $scope = "shop-permanent:products-{$a->id}";
        $this->deleteJson("{$url}?force_delete=1")->assertForbidden()->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED')->assertJsonPath('scope', $scope);
        $this->confirmPassword("shop-permanent:products-{$b->id}");
        $this->deleteJson("{$url}?force_delete=1")->assertForbidden();
        $this->confirmPassword($scope);
        $this->deleteJson("{$url}?force_delete=1")->assertNoContent();
        $this->assertNull($a->fresh());
        $this->deleteJson("/api/shop/products/{$b->id}?force_delete=1")->assertNoContent();
        $this->deleteJson('/api/shop/products/force-delete-all')->assertForbidden()->assertJsonPath('scope', 'shop-permanent:products-force-delete-all');
        $this->permanently("/api/shop/customers/{$customer->id}/anonymize", [], 'POST')->assertOk();
    }

    /**
     * @description Without the permission nobody sees or changes the purchase prices - in the product, its history and the stock movements;
     *   saving the product keeps the stored price.
     * @input Product (cost 60): detail, saved with cost 1, history, a receipt with a cost; the same with the permission.
     * @output No cost_price_eur, still 60, hidden in the history, movement without a cost; then 60, 45, the values, the cost.
     */
    public function test_purchase_prices(): void
    {
        $product = $this->product(['name' => 'Lamp', 'stock_quantity' => 5]);
        $price = ShopProductPrice::where('product_id', $product->id)->sole();
        $save = fn (float $cost, float $sale) => $this->putJson("/api/shop/products/{$product->id}", ['name' => 'Lamp', 'prices' => ['vat_rate' => 21, 'price_eur_with_vat' => $sale, 'cost_price_eur' => $cost]])->assertOk();
        $receipt = fn () => $this->postJson('/api/shop/stock/movements', ['reason' => 'receipt', 'update_cost' => true, 'items' => [['product_id' => $product->id, 'pieces' => 1, 'unit_cost' => 33]]])->assertCreated();
        $history = fn () => collect($this->getJson("/api/core/record-history/shop_product/{$product->id}")->assertOk()->json('data'))->pluck('changes')->flatten(1)->firstWhere('field', 'cost_price_eur');
        $price->update(['cost_price_eur' => 61]);
        $price->update(['cost_price_eur' => 60]);

        $keys = ['shop-products-view', 'shop-products-update', 'shop-stock-view', 'shop-stock-update'];
        $this->signIn($this->userWith($keys));
        $this->getJson("/api/shop/products/{$product->id}")->assertOk()->assertJsonMissingPath('data.prices.cost_price_eur');
        $save(1, 99)->assertJsonMissingPath('data.prices.cost_price_eur');
        $this->assertEquals([60, 99], [$price->fresh()->cost_price_eur, $price->fresh()->price_eur_with_vat]);
        $this->assertSame(['field' => 'cost_price_eur', 'hidden' => true], $history());
        $receipt()->assertJsonMissingPath('data.0.unit_cost');
        $this->assertEquals([null, 60], [ShopStockMovement::latest('id')->first()->unit_cost, $price->fresh()->cost_price_eur]);

        $this->signIn($this->userWith([...$keys, 'shop-costs-view']));
        $this->getJson("/api/shop/products/{$product->id}")->assertOk()->assertJsonPath('data.prices.cost_price_eur', fn ($cost) => (float) $cost === 60.0);
        $save(45, 99);
        $this->assertEquals(45, $price->fresh()->cost_price_eur);
        $this->assertArrayNotHasKey('hidden', $history());
        $receipt()->assertJsonPath('data.0.unit_cost', fn ($cost) => (float) $cost === 33.0);
        $this->assertEquals(33, $price->fresh()->cost_price_eur);
    }
}
