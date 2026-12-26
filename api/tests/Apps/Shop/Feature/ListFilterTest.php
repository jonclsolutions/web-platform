<?php

/**
 * @file ListFilterTest.php
 * @path api/tests/Apps/Shop/Feature/ListFilterTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Conditions of the filter builder (ListFilter, filter audit 2026-11-30) on the
 *   e-shop lists: every declared field with every operator, the fields the old filter sent but
 *   the API ignored (A-01: order date and total, coupon code, payment / shipping method name and
 *   ID), the product price and sorting by the price (A-02).
 * @dependencies
 * - Tests\TestCase, ShopFixtures, Tests\Support\ChecksListFilters.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Http\Controllers\ShopComplaintController;
use App\Apps\Shop\Http\Controllers\ShopCouponController;
use App\Apps\Shop\Http\Controllers\ShopCustomerController;
use App\Apps\Shop\Http\Controllers\ShopLogController;
use App\Apps\Shop\Http\Controllers\ShopOrderController;
use App\Apps\Shop\Http\Controllers\ShopPaymentMethodController;
use App\Apps\Shop\Http\Controllers\ShopProductController;
use App\Apps\Shop\Http\Controllers\ShopPurchaseOrderController;
use App\Apps\Shop\Http\Controllers\ShopShippingMethodController;
use App\Apps\Shop\Http\Controllers\ShopSupplierController;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\Support\ChecksListFilters;
use Tests\TestCase;

/**
 * @description Conditions of the filter builder on the e-shop lists.
 */
class ListFilterTest extends TestCase
{
    use ShopFixtures;
    use ChecksListFilters;

    /**
     * @description Every field of the e-shop lists with every operator of its type answers 200;
     *   the fields of the admin pages are declared.
     * @input Sysadmin; one record of each list.
     * @output 200 for every field × operator.
     */
    public function test_every_field_of_the_shop_lists(): void
    {
        $this->signIn($this->sysadmin());
        $this->order($this->customer());
        $this->product();
        $this->coupon();
        $this->supplier();
        $this->paymentMethod();
        $this->shippingMethod();

        $this->assertEveryListCondition('/api/shop/orders', ShopOrderController::class, ['id', 'order_number', 'customer_email', 'status', 'payment_status', 'final_amount', 'created_at']);
        $this->assertEveryListCondition('/api/shop/customers', ShopCustomerController::class, ['id', 'email', 'first_name', 'last_name', 'is_active', 'created_at']);
        $this->assertEveryListCondition('/api/shop/complaints', ShopComplaintController::class, ['number', 'order_number', 'name', 'email', 'product_name', 'status', 'resolution', 'received_on', 'due_on']);
        $this->assertEveryListCondition('/api/shop/purchase-orders', ShopPurchaseOrderController::class, ['number', 'supplier_name', 'status', 'expected_on', 'created_at']);
        $this->assertEveryListCondition('/api/shop/products', ShopProductController::class, ['id', 'name', 'sku', 'category_id', 'supplier_id', 'is_active', 'is_featured', 'price', 'stock_quantity']);
        $this->assertEveryListCondition('/api/shop/suppliers', ShopSupplierController::class, ['id', 'name', 'ico', 'email', 'is_active']);
        $this->assertEveryListCondition('/api/shop/coupons', ShopCouponController::class, ['id', 'code', 'discount_type', 'is_active', 'valid_until']);
        $this->assertEveryListCondition('/api/shop/payment_methods', ShopPaymentMethodController::class, ['id', 'name', 'provider', 'is_active']);
        $this->assertEveryListCondition('/api/shop/shipping_methods', ShopShippingMethodController::class, ['id', 'name', 'shipping_type', 'is_active']);
        $this->assertEveryListCondition('/api/shop/logs', ShopLogController::class, ['id', 'event_type', 'user_plain', 'origin', 'created_at']);
    }

    /**
     * @description Orders: two states at once, the total amount and the day of creation work.
     * @input Orders: done 500 (1. 11.), cancelled 2 000 (10. 11.), new 900 (10. 11.).
     * @output status = done OR cancelled → 2; + total ≥ 1 000 → the cancelled one; created ≥ 5. 11.
     *   → the cancelled and the new one.
     */
    public function test_orders_by_states_amount_and_day(): void
    {
        $this->signIn($this->sysadmin());
        $c = $this->customer();
        $done = $this->order($c, ['status' => 'delivered', 'final_amount' => 500, 'created_at' => '2026-11-01 10:00:00']);
        $cancelled = $this->order($c, ['status' => 'cancelled', 'final_amount' => 2000, 'created_at' => '2026-11-10 10:00:00']);
        $new = $this->order($c, ['status' => 'pending', 'final_amount' => 900, 'created_at' => '2026-11-10 11:00:00']);
        foreach ([[$done, '2026-11-01 10:00:00'], [$cancelled, '2026-11-10 10:00:00'], [$new, '2026-11-10 11:00:00']] as [$order, $at]) {
            $order->forceFill(['created_at' => $at])->save();
        }
        $ids = function (array $conditions) {
            $ids = $this->getJson($this->withConditions('/api/shop/orders', $conditions))->assertOk()->json('data.*.id');
            sort($ids);
            return $ids;
        };

        $this->assertSame([$done->id, $cancelled->id], $ids([['status', 'eq', 'delivered'], ['status', 'eq', 'cancelled']]));
        $this->assertSame([$cancelled->id], $ids([['status', 'eq', 'delivered'], ['status', 'eq', 'cancelled'], ['final_amount', 'gte', '1000']]));
        $this->assertSame([$cancelled->id, $new->id], $ids([['created_at', 'gte', '2026-11-05']]));
    }

    /**
     * @description Coupons are filtered by the days of the installation, as the list shows them,
     *   whatever the zone of the admin (issue #86, audit 2026-12-03 3rd round V4).
     * @input Coupons valid from 2026-12-01 and from 2026-12-02 (days of Europe/Prague); filter
     *   valid_from = 2026-12-01 with X-Timezone America/New_York; valid_from ≥ 2026-12-02.
     * @output only the first coupon; only the second coupon.
     */
    public function test_coupons_by_days_of_the_installation(): void
    {
        $this->signIn($this->sysadmin());
        $first = $this->coupon(['code' => 'DEC1', 'valid_from' => '2026-12-01']);
        $second = $this->coupon(['code' => 'DEC2', 'valid_from' => '2026-12-02']);
        $ids = fn (array $conditions) => $this->getJson($this->withConditions('/api/shop/coupons', $conditions), ['X-Timezone' => 'America/New_York'])->assertOk()->json('data.*.id');

        $this->assertSame([$first->id], $ids([['valid_from', 'eq', '2026-12-01']]));
        $this->assertSame([$second->id], $ids([['valid_from', 'gte', '2026-12-02']]));
    }

    /**
     * @description Products by price and sorted by the price (it lives in another table, the list
     *   was sorted by the date instead - A-02).
     * @input Products with prices 121, 50, 300 (created in this order).
     * @output price > 100 → 121 and 300; sorted by price ascending → 50, 121, 300; descending → reverse.
     */
    public function test_products_by_price_and_sorted_by_price(): void
    {
        $this->signIn($this->sysadmin());
        $a = $this->product(['name' => 'A'], ['price_eur_with_vat' => 121]);
        $b = $this->product(['name' => 'B'], ['price_eur_with_vat' => 50]);
        $c = $this->product(['name' => 'C'], ['price_eur_with_vat' => 300]);

        $over = $this->getJson($this->withConditions('/api/shop/products', [['price', 'gt', '100']]))->assertOk()->json('data.*.id');
        sort($over);
        $this->assertSame([$a->id, $c->id], $over);

        $this->assertSame([$b->id, $a->id, $c->id], $this->getJson('/api/shop/products?sort_by=price_eur&sort_direction=asc')->assertOk()->json('data.*.id'));
        $this->assertSame([$c->id, $a->id, $b->id], $this->getJson('/api/shop/products?sort_by=price_eur&sort_direction=desc')->assertOk()->json('data.*.id'));
    }

    /**
     * @description Coupons, payment and shipping methods by the fields the old filter of the admin
     *   sent but the API ignored (A-01).
     * @input Coupons WINTER / SUMMER; payment methods Card / Transfer; shipping PPL / Zasilkovna.
     * @output code = WINTER → 1 coupon; payment name contains "card" → Card; shipping id = PPL's → PPL.
     */
    public function test_fields_the_old_filter_ignored(): void
    {
        $this->signIn($this->sysadmin());
        $this->coupon(['code' => 'WINTER']);
        $this->coupon(['code' => 'SUMMER']);
        $this->paymentMethod(['name' => 'Card', 'code' => 'card']);
        $this->paymentMethod(['name' => 'Transfer', 'code' => 'transfer']);
        $ppl = $this->shippingMethod(['name' => 'PPL', 'code' => 'ppl']);
        $this->shippingMethod(['name' => 'Zasilkovna', 'code' => 'zas']);

        $this->assertSame(['WINTER'], $this->getJson($this->withConditions('/api/shop/coupons', [['code', 'eq', 'WINTER']]))->assertOk()->json('data.*.code'));
        $this->assertSame(['Card'], $this->getJson($this->withConditions('/api/shop/payment_methods', [['name', 'contains', 'card']]))->assertOk()->json('data.*.name'));
        $this->assertSame(['PPL'], $this->getJson($this->withConditions('/api/shop/shipping_methods', [['id', 'eq', (string) $ppl->id]]))->assertOk()->json('data.*.name'));
    }
}
