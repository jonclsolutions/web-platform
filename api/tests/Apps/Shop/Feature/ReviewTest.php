<?php

/**
 * @file ReviewTest.php
 * @path tests/Apps/Shop/Feature/ReviewTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reviews of the goods: only the buyer of a delivered order, once for each product, what the storefront shows, deleting, personal data, the part switched off.
 * @dependencies ShopFixtures
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopReview;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Services\CustomerDataExport;
use Illuminate\Testing\TestResponse;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    use ShopFixtures;
    use CommonFixtures;

    /**
     * @description An e-shop with everything on.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        ShopSiteSetting::create(['is_shop_active' => true, 'switched_off' => []]);
    }

    /** @description The buyer sends a review from the page of the order. */
    private function review(ShopOrder $order, array $data, ?string $key = null): TestResponse
    {
        return $this->postJson("/api/shop/public/orders/{$order->order_number}/review", ['key' => $key ?? $order->accessKey()] + $data);
    }

    /**
     * @description Who can review what.
     * @input A sent order, then delivered, with a mug twice; other goods; a wrong key; six stars; a second review of the same goods; the review taken back.
     * @output 409, one offered product, 409, 404, 422; the second replaces the first; nothing is left.
     */
    public function test_only_the_buyer_of_delivered_goods(): void
    {
        [$mug, $other] = [$this->product(['name' => 'Hrnek']), $this->product(['name' => 'Jiné'])];
        $order = $this->order(null, ['status' => 'shipped'], [[$mug, 1], [$mug, 2]]);
        $this->review($order, ['product_id' => $mug->id, 'rating' => 5])->assertStatus(409);
        $order->update(['status' => 'delivered']);

        $this->postJson("/api/shop/public/orders/{$order->order_number}", ['key' => $order->accessKey()])->assertOk()
            ->assertJsonPath('data.reviews', [['product_id' => $mug->id, 'name' => 'Hrnek', 'rating' => null, 'author' => null, 'content' => null]]);
        $this->review($order, ['product_id' => $other->id, 'rating' => 5])->assertStatus(409);
        $this->review($order, ['product_id' => $mug->id, 'rating' => 5], str_repeat('a', 40))->assertNotFound();
        $this->review($order, ['product_id' => $mug->id, 'rating' => 6])->assertStatus(422);
        $this->review($order, ['product_id' => $mug->id, 'rating' => 5, 'author' => 'Jana', 'content' => 'Pěkný'])->assertOk()->assertJsonPath('data.reviews.0.rating', 5);
        $this->review($order, ['product_id' => $mug->id, 'rating' => 2, 'content' => 'Praskl'])->assertOk()->assertJsonPath('data.reviews.0.author', null);
        $this->assertSame([2], ShopReview::pluck('rating')->all());
        $this->review($order, ['product_id' => $mug->id])->assertOk()->assertJsonPath('data.reviews.0.rating', null);
        $this->assertSame(0, ShopReview::count());
    }

    /**
     * @description What the storefront shows.
     * @input Reviews of 5 and 2 stars from two orders; a row without an order; the part switched off.
     * @output 3.5 of 2 in the catalogue and in the detail; the texts newest first without the order; then nothing and 404.
     */
    public function test_storefront(): void
    {
        $mug = $this->product(['name' => 'Hrnek']);
        foreach ([[5, 'Jana', '<b>Pěkný</b>'], [2, null, null]] as $i => [$rating, $author, $content]) {
            $this->travelTo("2026-06-1{$i} 10:00:00");
            $this->review($this->order(null, ['status' => 'delivered'], [[$mug, 1]]), ['product_id' => $mug->id, 'rating' => $rating, 'author' => $author, 'content' => $content])->assertOk();
        }
        ShopReview::create(['product_id' => $mug->id, 'rating' => 1]);

        $this->getJson('/api/shop/public/products')->assertOk()->assertJsonPath('data.0.reviews', ['average' => 3.5, 'count' => 2]);
        $this->getJson("/api/shop/public/products/{$mug->slug}")->assertOk()->assertJsonPath('meta.reviews', ['average' => 3.5, 'count' => 2]);
        $rows = $this->getJson("/api/shop/public/products/{$mug->id}/reviews")->assertOk()->json('data');
        $this->assertSame([[2, null, null], [5, 'Jana', '<b>Pěkný</b>']], array_map(fn (array $row) => [$row['rating'], $row['author'], $row['content']], $rows));
        $this->assertSame(['id', 'rating', 'author', 'content', 'created_at'], array_keys($rows[0]));

        ShopSiteSetting::first()->update(['switched_off' => ['reviews']]);
        $this->getJson('/api/shop/public/products')->assertOk()->assertJsonMissingPath('data.0.reviews');
        $this->getJson("/api/shop/public/products/{$mug->id}/reviews")->assertNotFound();
        $order = ShopOrder::first();
        $this->review($order, ['product_id' => $mug->id, 'rating' => 1])->assertStatus(409);
        $this->review($order, ['product_id' => $mug->id])->assertOk();
        $this->assertSame(2, ShopReview::count());
    }

    /**
     * @description The administration.
     * @input A review; a list with a filter and a search; deleting without and with the permission; the part switched off.
     * @output The row with the goods and the order; 403; deleted for good, the log has no text of the buyer; 404.
     */
    public function test_administration(): void
    {
        $mug = $this->product(['name' => 'Hrnek']);
        $order = $this->order(null, ['status' => 'delivered'], [[$mug, 1]]);
        $this->review($order, ['product_id' => $mug->id, 'rating' => 1, 'author' => 'Jana', 'content' => 'Tajný text'])->assertOk();
        $id = ShopReview::value('id');

        $this->signIn($this->userWith(['view-eshop', 'shop-reviews-view']));
        $this->getJson('/api/shop/reviews?search=hrnek')->assertOk()->assertJsonPath('data.0.product_name', 'Hrnek')->assertJsonPath('data.0.order_number', $order->order_number);
        $this->getJson('/api/shop/reviews?search=lampa')->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/shop/reviews/{$id}")->assertOk()->assertJsonPath('data.content', 'Tajný text');
        $this->deleteJson("/api/shop/reviews/{$id}")->assertForbidden();

        $this->signIn($this->userWith(['view-eshop', 'shop-reviews-view', 'shop-reviews-delete']));
        $this->deleteJson("/api/shop/reviews/{$id}")->assertNoContent();
        $this->assertSame(0, ShopReview::count());
        $this->assertShopLog('delete', 'Hrnek');
        $this->assertDatabaseMissing('shop_logs', ['description' => 'Tajný text']);
        ShopSiteSetting::first()->update(['switched_off' => ['reviews']]);
        $this->getJson('/api/shop/reviews')->assertNotFound();
    }

    /**
     * @description Personal data of the buyer.
     * @input Two customers with a review; the export of the first one, his erasure; the order of the second one anonymized by the retention.
     * @output The export has the review; it goes with the customer; the other one with the order.
     */
    public function test_personal_data(): void
    {
        $mug = $this->product();
        [$jana, $petr] = [$this->customer(['email' => 'jana@example.com']), $this->customer(['email' => 'petr@example.com'])];
        foreach ([$jana, $petr] as $customer) {
            $this->review($this->order($customer, ['status' => 'delivered'], [[$mug, 1]]), ['product_id' => $mug->id, 'rating' => 4, 'content' => 'Dobré'])->assertOk();
        }
        $this->assertSame('Dobré', CustomerDataExport::of($jana)['orders'][0]['reviews'][0]['content']);
        $jana->anonymize();
        $this->assertSame([$petr->orders()->value('id')], ShopReview::pluck('order_id')->all());
        $petr->orders()->first()->anonymize();
        $this->assertSame(0, ShopReview::count());
    }

    /**
     * @description The review stays the buyer's also after the goods were sent back.
     * @input Two goods, one reviewed; the order becomes returned; a change, a review of the other goods, the review deleted.
     * @output Only the reviewed goods are offered; changed; 409; nothing is left and nothing is offered.
     */
    public function test_a_review_can_be_deleted_after_a_return(): void
    {
        [$mug, $cup] = [$this->product(['name' => 'Hrnek']), $this->product(['name' => 'Podšálek'])];
        $order = $this->order(null, ['status' => 'delivered'], [[$mug, 1], [$cup, 1]]);
        $this->review($order, ['product_id' => $mug->id, 'rating' => 1, 'content' => 'Praskl'])->assertOk();
        $order->update(['status' => 'returned']);
        $this->assertSame([$mug->id], array_column($this->review($order, ['product_id' => $mug->id, 'rating' => 3])->assertOk()->json('data.reviews'), 'product_id'));
        $this->review($order, ['product_id' => $cup->id, 'rating' => 3])->assertStatus(409);
        $this->review($order, ['product_id' => $mug->id])->assertOk()->assertJsonPath('data.reviews', []);
        $this->assertSame(0, ShopReview::count());
    }
}
