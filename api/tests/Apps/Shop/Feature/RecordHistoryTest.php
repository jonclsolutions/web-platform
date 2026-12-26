<?php

/**
 * @file RecordHistoryTest.php
 * @path api/tests/Apps/Shop/Feature/RecordHistoryTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of records in the shop (issue #82): a product with its parts
 *   (variants, prices) and categories in one history, an order with its items, a part removed and
 *   a record deleted for good, the anonymisation of a customer (the history forgotten, only the
 *   entry "anonymised" stays), the shop types readable under the permission of their detail.
 * @dependencies
 * - Tests\TestCase, ShopFixtures; RecordHistory, CoreRecordHistory, the endpoint
 *   core/record-history/{type}/{id}.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Models\Core\CoreRecordHistory;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description Shop records in the history.
 */
class RecordHistoryTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description A product created in the admin with categories, variants and prices has one
     *   history: the product, its categories and its parts (named), all of one request; a change
     *   and a removal of a variant follow; the categories changed later are an entry too.
     * @input POST shop/products {category X, prices, variants M + L}; the variant M renamed, L
     *   deleted; syncCategories([]) ; GET core/record-history/shop_product/{id}.
     * @output Own entries: created (with the categories [X] and the stock 7 of the same request),
     *   categories [X] → []; parts: variants M and
     *   L created, prices created, M renamed, L deleted - with their names; one request id for the
     *   creation; 403 without shop-products-view.
     */
    public function test_product_with_its_parts_and_categories(): void
    {
        $admin = $this->signIn($this->userWith(['shop-products-view', 'shop-products-create']));
        $x = $this->category(['name' => 'X']);
        $price = ['vat_rate' => 21, 'price_eur_without_vat' => 50, 'price_eur_with_vat' => 60.5];
        $id = $this->postJson('/api/shop/products', [
            'name' => 'Desk Lamp', 'category_ids' => [$x->id], 'prices' => $price,
            'variants' => [['variant_name' => 'M', 'stock_quantity' => 3, 'prices' => $price], ['variant_name' => 'L', 'stock_quantity' => 4, 'prices' => $price]],
        ])->assertCreated()->json('data.id');
        $creation = CoreRecordHistory::where('record_type', 'shop_product')->where('record_id', $id)->value('request_id');

        $m = ShopProductVariant::where('variant_name', 'M')->sole();
        $m->update(['variant_name' => 'Medium']);
        ShopProductVariant::where('variant_name', 'L')->sole()->delete();
        ShopProduct::findOrFail($id)->syncCategories([], null);

        $entries = collect($this->getJson("/api/core/record-history/shop_product/{$id}?per_page=100")->assertOk()->json('data'))->reverse()->values();
        $own = $entries->where('record.own', true)->values();
        // the categories and the recount of the stock of the creating request are in the entry "created"
        $this->assertSame('created', $own[0]['event']);
        $first = collect($own[0]['changes'])->keyBy('field');
        $this->assertSame([['X'], 7], [$first['categories']['new'], $first['stock_quantity']['new']]);
        $this->assertSame([
            [['field' => 'categories', 'old' => ['X'], 'new' => []]],
        ], $own->where('event', 'updated')->pluck('changes')->values()->all());

        $parts = $entries->where('record.own', false)->map(fn ($entry) => [$entry['record']['type'], $entry['event'], $entry['record']['label']])->values()->all();
        $this->assertContains(['shop_product_variant', 'created', 'M'], $parts);
        $this->assertContains(['shop_product_variant', 'created', 'L'], $parts);
        $this->assertContains(['shop_product_variant', 'updated', 'Medium'], $parts);
        $this->assertContains(['shop_product_variant', 'deleted', 'L'], $parts);
        $this->assertContains(['shop_product_price', 'created', null], $parts);
        $this->assertSame([$creation], $entries->where('event', 'created')->pluck('request_id')->unique()->values()->all());
        $this->assertSame($admin->user_email, $entries[0]['actor']['label']);

        $this->signIn($this->userWith(['shop-orders-view']));
        $this->getJson("/api/core/record-history/shop_product/{$id}")->assertForbidden();
    }

    /**
     * @description A product deleted for good takes the history of its parts with it; a variant
     *   emptied from the trash is not removed twice.
     * @input A product with a variant: the variant trashed then force-deleted; the product
     *   force-deleted.
     * @output One "deleted" entry of the variant before the product goes; then nothing of the
     *   product or its parts.
     */
    public function test_product_deleted_for_good(): void
    {
        $product = $this->product();
        $variant = $this->variant($product);
        $variant->delete();
        $variant->forceDelete();
        $this->assertSame(1, CoreRecordHistory::where('record_type', 'shop_product_variant')->where('record_id', $variant->id)->where('event', 'deleted')->count());

        $product->forceDelete();
        $this->assertSame(0, CoreRecordHistory::where(fn ($q) => $q->where('record_type', 'shop_product')->where('record_id', $product->id))
            ->orWhere(fn ($q) => $q->where('parent_type', 'shop_product')->where('parent_id', $product->id))->count());
    }

    /**
     * @description An order shows its items in its history.
     * @input An order of Eva (eva@example.com) with one item (Desk Lamp); GET core/record-history/shop_order/{id}.
     * @output The order created and the item created named "Desk Lamp"; the customer reference
     *   without a name (no e-mail of Eva in the history of the order).
     */
    public function test_order_with_its_items(): void
    {
        $order = $this->order($this->customer(['email' => 'eva@example.com']), [], [[$this->product(['name' => 'Desk Lamp']), 2]]);
        $this->signIn($this->userWith(['shop-orders-view']));

        $entries = $this->getJson("/api/core/record-history/shop_order/{$order->id}")->assertOk()->json('data');
        $this->assertSame([['shop_order_item', 'Desk Lamp'], ['shop_order', null]], array_map(fn ($entry) => [$entry['record']['type'], $entry['record']['label']], $entries));
        $this->assertSame('system', $entries[0]['actor']['type']);
        // the customer is a reference without a name - his e-mail is his personal data (audit #22)
        $customer = collect($entries[1]['changes'])->firstWhere('field', 'customer_id');
        $this->assertArrayNotHasKey('new_label', $customer);
        $this->assertStringNotContainsString('eva@example.com', json_encode($entries[1]));
    }

    /**
     * @description Anonymising a customer forgets his history (it holds his old personal values);
     *   only the entry "anonymised" with who did it stays.
     * @input A customer Eva (eva@example.com, phone) changed once; POST anonymize as an admin.
     * @output One entry: anonymized, the admin, no changes; no trace of Eva's e-mail or phone.
     */
    public function test_anonymize_forgets_the_history(): void
    {
        $customer = $this->customer(['email' => 'eva@example.com', 'phone' => '+420 777 111 222']);
        $customer->update(['phone' => '+420 777 333 444']);
        $admin = $this->signIn($this->userWith(['shop-customers-view', 'shop-customers-delete', 'shop-delete-permanently']));

        $this->permanently("/api/shop/customers/{$customer->id}/anonymize", [], 'POST')->assertOk();

        $entries = CoreRecordHistory::where('record_type', 'shop_customer')->where('record_id', $customer->id)->get();
        $this->assertSame([['anonymized', $admin->user_email, []]], $entries->map(fn ($entry) => [$entry->event, $entry->actor_label, $entry->changes])->all());
        $this->assertStringNotContainsString('eva@example.com', json_encode(CoreRecordHistory::all()->toArray()));
        // the whole numbers - '777' alone also appears in a random request id now and then
        foreach (['777 111 222', '777 333 444'] as $phone) {
            $this->assertStringNotContainsString($phone, json_encode(CoreRecordHistory::all()->toArray(), JSON_UNESCAPED_UNICODE));
        }
    }
}
