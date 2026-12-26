<?php

/**
 * @file ShopModelsTest.php
 * @path api/tests/Apps/Shop/Unit/ShopModelsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the shop models: coupon validity rules, query scopes, relations
 *   and helpers not reached through the API, order number sequence, stock re-summing and the
 *   status labels.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures; Storage fake (public disk).
 */

namespace Tests\Apps\Shop\Unit;

use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Models\ShopProductPrice;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\Shop\Support\ShopFixtures;
use App\Apps\Shop\Services\OrderStock;
use Tests\TestCase;

/**
 * @description App\Apps\Shop\Models\*.
 */
class ShopModelsTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description Why a coupon cannot be used: inactive or deleted, outside its dates, used up, below the
     *   minimum, no goods it applies to.
     * @input Coupons: plain; inactive; trashed; future; expired; used up (2/2); unlimited (max 0); minimum 100 with
     *   goods 50 / 100 / unknown; discountable goods 0.
     * @output null; invalid ×2; not_started; expired; used_up; null; min_amount / null / null; other_goods.
     */
    public function test_coupon_refusal(): void
    {
        $why = fn (array $attributes, ?float $goods = null, ?float $discountable = null) => $this->coupon($attributes)->refusal($goods, $discountable);
        $this->assertNull($why(['code' => 'A']));
        $this->assertSame('invalid', $why(['code' => 'B', 'is_active' => false]));
        $trashed = $this->coupon(['code' => 'T']);
        $trashed->delete();
        $this->assertSame('invalid', $trashed->refusal());
        $this->assertSame('not_started', $why(['code' => 'C', 'valid_from' => now()->addDays(2)]));
        $this->assertSame('expired', $why(['code' => 'D', 'valid_until' => now()->subDays(2)]));
        $this->assertSame('used_up', $why(['code' => 'E', 'max_usage' => 2, 'usage_count' => 2]));
        $this->assertNull($why(['code' => 'F', 'max_usage' => 0, 'usage_count' => 9, 'valid_from' => now()->subDay(), 'valid_until' => now()->addDay()]));
        $minimum = $this->coupon(['code' => 'G', 'min_order_amount' => 100]);
        $this->assertSame(['min_amount', null, null], [$minimum->refusal(50), $minimum->refusal(100), $minimum->refusal()]);
        $this->assertSame('other_goods', $why(['code' => 'H'], 50, 0));
    }

    /**
     * @description The validity of a coupon is compared by whole seconds (2nd round R7): the stored
     *   end "23:59:59" lasts to the end of that second, not half a second less.
     * @input A coupon valid 2026-12-31 (the installation day); moments 23:59:59.900 and 00:00:00 of
     *   the next day (installation zone); 2026-11-30 23:59:59.900 for a coupon from 2026-12-01.
     * @output null (valid); 'expired'; 'not_started'.
     */
    public function test_coupon_validity_by_whole_seconds(): void
    {
        $zone = config('app.display_timezone');
        $coupon = $this->coupon(['code' => 'SEC', 'valid_from' => '2026-12-01', 'valid_until' => '2026-12-31'])->fresh();
        $this->assertNull($coupon->validity(\Carbon\Carbon::parse('2026-12-31 23:59:59.900', $zone)));
        $this->assertSame('expired', $coupon->validity(\Carbon\Carbon::parse('2027-01-01 00:00:00', $zone)));
        $this->assertSame('not_started', $coupon->validity(\Carbon\Carbon::parse('2026-11-30 23:59:59.900', $zone)));
        $this->assertNull($coupon->validity(\Carbon\Carbon::parse('2026-12-01 00:00:00', $zone)));
    }

    /**
     * @description Query scopes of customers, orders, products and images.
     * @input Active / inactive customer; orders pending+paid, canceled+pending, returned; featured /
     *        normal product; images: primary of the product, variant image.
     * @output Each scope returns the expected rows.
     */
    public function test_scopes(): void
    {
        $active = $this->customer();
        $this->customer(['email' => 'off@x.cz', 'is_active' => false]);
        $this->assertSame([$active->id], ShopCustomer::active()->pluck('id')->all());

        $paid = $this->order($active, ['payment_status' => 'paid']);
        $waiting = $this->order($this->customer(['email' => 'w@x.cz']));
        $canceled = $this->order($active, ['status' => 'canceled']);
        $this->assertSame('unpaid', $canceled->payment_status); // nobody waits for the money of an ended order
        $this->order($active, ['status' => 'returned', 'payment_status' => 'refunded']);
        $this->assertSame([$paid->id, $waiting->id], ShopOrder::active()->pluck('id')->all());
        $this->assertSame([$paid->id], ShopOrder::paid()->pluck('id')->all());
        $this->assertSame([$waiting->id], ShopOrder::pending()->pluck('id')->all());

        $featured = $this->product(['is_featured' => true]);
        $this->product();
        $this->assertSame([$featured->id], ShopProduct::featured()->pluck('id')->all());

        Storage::fake('public');
        $variant = $this->variant($featured);
        $primary = $this->image($featured, 'p.jpg', ['is_primary' => true]);
        $variantImage = $this->image($featured, 'v.jpg', ['variant_id' => $variant->id, 'is_primary' => true]);
        $this->assertSame([$primary->id], ShopProductImage::primary()->pluck('id')->all());
        $this->assertSame([$primary->id], ShopProductImage::productImages()->pluck('id')->all());
        $this->assertSame([$variantImage->id], ShopProductImage::variantImages($variant->id)->pluck('id')->all());
    }

    /**
     * @description Relations and helpers: customer orders, supplier products, order item links
     *   and display name, product order items / primary image URL / ordered images, image owner
     *   + paths, price owner, variant owner.
     * @input Customer with an order of product P (variant V) by supplier S; P images (sort 2, 1 primary).
     * @output All relations resolve; display names; URL / path end with products/<file>; null URL without image.
     */
    public function test_relations_and_helpers(): void
    {
        Storage::fake('public');
        $supplier = $this->supplier();
        $product = $this->product(['name' => 'Lamp', 'supplier_id' => $supplier->id]);
        $variant = $this->variant($product, ['variant_name' => 'Black'], ['price_eur_with_vat' => 50]);
        $customer = $this->customer();
        $order = $this->order($customer, [], [[$product, 1, $variant], [$product, 2]]);
        [$withVariant, $plain] = ShopOrderItem::orderBy('id')->get()->all();
        $this->image($product, 'b.jpg', ['sort_order' => 2]);
        $primary = $this->image($product, 'a.jpg', ['sort_order' => 1, 'is_primary' => true, 'variant_id' => $variant->id]);

        $this->assertTrue($customer->orders->sole()->is($order));
        $this->assertTrue($supplier->products->sole()->is($product));
        $this->assertTrue($withVariant->order->is($order));
        $this->assertTrue($withVariant->product->is($product));
        $this->assertTrue($withVariant->variant->is($variant));
        $this->assertSame('Lamp - Black', $withVariant->getDisplayName());
        $this->assertSame('Lamp', $plain->getDisplayName());
        $this->assertSame(2, $product->orderItems()->count());
        $this->assertStringEndsWith('/storage/products/a.jpg', $product->getPrimaryImageUrl());
        $this->assertSame(['a.jpg', 'b.jpg'], $product->getOrderedImages()->pluck('image_path')->all());
        $this->assertTrue($primary->product->is($product));
        $this->assertTrue($primary->variant->is($variant));
        $this->assertStringEndsWith('app/public/products/a.jpg', $primary->getFullPath());
        $this->assertTrue($variant->prices->product->is($product));
        $this->assertTrue($variant->product->is($product));
        $this->assertTrue(ShopProductPrice::whereNull('variant_id')->sole()->product->is($product));
        $this->assertNull($this->product()->getPrimaryImageUrl());
    }

    /**
     * @description Order numbers are YYYYMM + 4-digit sequence per month (trashed orders count),
     *   a new month starts again at 0001.
     * @input Two orders in October 2026 (one trashed), then one in November; 2026-12-31 23:30 UTC
     *   (installation Europe/Prague); an older month with 9999 orders from before the series.
     * @output 2026100001, 2026100002, next 2026100003; November 2026110001; January 2027010001; 20260910000, 20260910001.
     */
    public function test_order_number_sequence(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 23));
        $first = $this->order();
        $second = $this->order();
        $second->delete();

        $this->assertSame(['2026100001', '2026100002'], [$first->order_number, $second->order_number]);
        $this->assertSame('2026100003', ShopOrder::generateOrderNumber());
        $this->travelTo(now()->setDate(2026, 11, 2));
        $this->assertSame('2026110001', ShopOrder::generateOrderNumber());
        // the month of the installation (3rd round V1): 31. 12. 23:30 UTC is 1. 1. 0:30 in Prague
        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 23:30:00', 'UTC'));
        $this->assertSame('2027010001', ShopOrder::generateOrderNumber());

        // the last order of the four digits does not stop the shop, its successors follow in order
        $first->update(['order_number' => '2026099999']);
        $this->travelTo(now()->setDate(2026, 9, 5));
        $this->assertSame(['20260910000', '20260910001'], [ShopOrder::generateOrderNumber(), ShopOrder::generateOrderNumber()]);
        \Illuminate\Support\Facades\DB::table('shop_number_series')->where('name', '202609')->delete();
        $second->forceFill(['order_number' => '20260910005'])->save();
        $this->assertSame('20260910006', ShopOrder::generateOrderNumber());
    }

    /**
     * @description Status labels (English, finding #29) fall back to the raw value; product
     *   stock follows its variants (saved / deleted); a product without category is inactive;
     *   restoring stock ignores items whose product / variant no longer exist.
     * @input Order statuses; variants 2 + 3 then one deleted; product saved without category;
     *        order with items of a trashed variant and a trashed product.
     * @output Labels; stock 5 then 3; is_active false; OrderStock::release() without error.
     */
    public function test_labels_stock_and_product_rules(): void
    {
        $order = $this->order(null, ['status' => 'shipped', 'payment_status' => 'cod']);
        $this->assertSame(['Shipped', 'Cash on delivery'], [$order->getStatusLabel(), $order->getPaymentStatusLabel()]);
        $this->assertSame(['Awaiting confirmation', 'Confirmed', 'Processing', 'Shipped', 'Delivered', 'Returned', 'Canceled'], array_values(ShopOrder::getStatusOptions()));
        $order->forceFill(['status' => 'lost', 'payment_status' => 'unpaid']);
        $this->assertSame(['lost', 'Not paid'], [$order->getStatusLabel(), $order->getPaymentStatusLabel()]);
        $this->assertCount(7, ShopOrder::getStatusOptions());
        $this->assertCount(6, ShopOrder::getPaymentStatusOptions());

        $product = $this->product();
        $this->variant($product, ['stock_quantity' => 2]);
        $second = $this->variant($product, ['variant_name' => 'B', 'stock_quantity' => 3]);
        $this->assertSame(5, $product->fresh()->stock_quantity);
        $second->delete();
        $this->assertSame(2, $product->fresh()->stock_quantity);

        $loose = $this->product(['category_id' => null]);
        $this->assertFalse($loose->is_active);

        $gone = $this->variant($product, ['variant_name' => 'Gone']);
        $removed = $this->product();
        $orphan = $this->order(null, [], [[$product, 1, $gone], [$removed, 4]]);
        $gone->delete();
        $removed->delete();
        OrderStock::release($orphan->load('items'));
        $this->assertSame(2, $product->fresh()->stock_quantity);
    }
}
