<?php

/**
 * @file ShopDashboardTest.php
 * @path api/tests/Apps/Shop/Feature/ShopDashboardTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the dashboard of the e-shop (ShopDashboardSource through the
 *   shared endpoints core/dashboard/trends|attention, module=shop): the revenue of the paid orders
 *   that were not cancelled or returned (money in EUR, summed by day), all orders with the filter
 *   of their state, the average order, the lost orders, new customers with the number of all,
 *   the permissions, and the attention (orders to process, low stock, errors of the log).
 * @dependencies
 * - Tests\TestCase, ShopFixtures; the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Http\Controllers\ShopDashboardController;
use App\Apps\Shop\Models\ShopLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description GET /api/core/dashboard/trends|attention?module=shop.
 */
class ShopDashboardTest extends TestCase
{
    use ShopFixtures;

    /** @description Every page of the dashboard. */
    private const ALL = ['view-eshop', 'shop-view-dashboard', 'shop-orders-view', 'shop-customers-view', 'shop-products-view', 'shop-view-logs'];

    /**
     * @description Freezes the clock.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
    }

    /**
     * @description Unfreezes the clock.
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description An order made at a moment.
     * @param string $at "Y-m-d H:i:s" UTC.
     * @param array<string, mixed> $attributes Columns of the order.
     * @return void
     */
    private function orderAt(string $at, array $attributes): void
    {
        $order = $this->order(null, $attributes);
        DB::table('shop_orders')->where('id', $order->id)->update(['created_at' => $at]);
    }

    /**
     * @description The sales: revenue only of the paid orders that were not cancelled / returned,
     *   the average of them, all orders (narrowed by their state in the chart), the lost ones;
     *   the customers with the number of all.
     * @input Sysadmin; orders (UTC): 6. 12. paid delivered 100.50, 6. 12. paid shipped 200, 5. 12.
     *   pending unpaid 50, 4. 12. paid canceled 70, 20. 10. paid delivered 80 (previous period);
     *   range 1m, X-Timezone UTC, filter_order_status=pending.
     * @output revenue, orders, avg_order, lost_orders (sales), customers (customers), changes,
     *   log_entries, errors (operation); revenue money EUR 300.5 (current[28] 300.5) vs 80; avg
     *   150.25 vs 80; orders 4 with the states [canceled, delivered, pending, shipped], pending 1;
     *   lost_orders 1 up_bad; customers 5 with total 5.
     */
    public function test_sales_metrics(): void
    {
        $this->signIn($this->sysadmin());
        $this->orderAt('2026-12-06 12:00:00', ['status' => 'delivered', 'payment_status' => 'paid', 'final_amount' => 100.50]);
        $this->orderAt('2026-12-06 15:00:00', ['status' => 'shipped', 'payment_status' => 'paid', 'final_amount' => 200]);
        $this->orderAt('2026-12-05 12:00:00', ['status' => 'pending', 'payment_status' => 'pending', 'final_amount' => 50]);
        $this->orderAt('2026-12-04 12:00:00', ['status' => 'canceled', 'payment_status' => 'paid', 'final_amount' => 70]);
        $this->orderAt('2026-10-20 12:00:00', ['status' => 'delivered', 'payment_status' => 'paid', 'final_amount' => 80]);

        $data = $this->getJson('/api/core/dashboard/trends?module=shop&range=1m&filter_order_status=pending', ['X-Timezone' => 'UTC'])->assertOk()->json('data');
        $metrics = collect($data['metrics'])->keyBy('key');

        $this->assertSame(['revenue', 'orders', 'avg_order', 'lost_orders', 'customers', 'changes', 'log_entries', 'errors'], array_column($data['metrics'], 'key'));
        $this->assertSame(['sales', 'sales', 'sales', 'sales', 'customers', 'operation', 'operation', 'operation'], array_column($data['metrics'], 'group'));
        $revenue = $metrics['revenue'];
        $this->assertSame(['money', 'EUR', 'up_good', 300.5, 80, 300.5], [$revenue['unit'], $revenue['currency'], $revenue['tone'], $revenue['current_sum'], $revenue['previous_sum'], $revenue['current'][28]]);
        $this->assertSame(['money', 150.25, 80], [$metrics['avg_order']['unit'], $metrics['avg_order']['current_sum'], $metrics['avg_order']['previous_sum']]);
        $this->assertSame([4, ['canceled', 'delivered', 'pending', 'shipped'], 1], [$metrics['orders']['current_sum'], $metrics['orders']['filter']['options'], $metrics['orders']['filtered']['current_sum']]);
        $this->assertSame(['count', null], [$metrics['orders']['unit'], $metrics['orders']['currency']]);
        $this->assertSame([1, 'up_bad'], [$metrics['lost_orders']['current_sum'], $metrics['lost_orders']['tone']]);
        $this->assertSame([5, 5], [$metrics['customers']['current_sum'], $metrics['customers']['total']]);
    }

    /**
     * @description The sales need the orders, the customers their page; nothing without the
     *   dashboard page.
     * @input Tab + dashboard + customers; tab + every page but the dashboard.
     * @output [customers]; nothing.
     */
    public function test_permissions(): void
    {
        $this->signIn($this->userWith(['view-eshop', 'shop-view-dashboard', 'shop-customers-view']));
        $this->assertSame(['customers'], array_column($this->getJson('/api/core/dashboard/trends?module=shop')->json('data.metrics'), 'key'));

        $this->signIn($this->userWith(array_values(array_diff(self::ALL, ['shop-view-dashboard']))));
        $this->getJson('/api/core/dashboard/trends?module=shop')->assertOk()->assertJsonPath('data.metrics', []);
        $this->getJson('/api/core/dashboard/attention?module=shop')->assertOk()->assertJsonPath('data.items', []);
    }

    /**
     * @description Attention: orders waiting for processing (pending / confirmed / processing),
     *   active products at or under their warning level (an inactive one does not count), errors
     *   of the log of the last day.
     * @input An account with every page; orders pending, processing, delivered; products 2 / 5
     *   (warning 5), 1 inactive, 20 in stock; an error an hour ago.
     * @output orders_open 2 (preset open), low_stock 1 (preset low_stock), errors_recent 1.
     */
    public function test_attention(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $this->getJson('/api/core/dashboard/attention?module=shop')->assertOk()->assertJsonPath('data.items', []);

        $this->order(null, ['status' => 'pending']);
        $this->order(null, ['status' => 'processing']);
        $this->order(null, ['status' => 'delivered']);
        $this->product(['stock_quantity' => 2, 'stock_warning_level' => 5]);
        $this->product(['stock_quantity' => 1, 'stock_warning_level' => 5, 'is_active' => false]);
        $this->product(['stock_quantity' => 20, 'stock_warning_level' => 5]);
        ShopLog::query()->insert(['origin' => 'system', 'event_type' => 'error', 'module' => 'ShopOrder', 'description' => 'Payment failed', 'created_at' => now()->subHour()]);

        $items = collect($this->getJson('/api/core/dashboard/attention?module=shop')->assertOk()->json('data.items'))->keyBy('key');
        $this->assertSame(['orders_open', 'low_stock', 'errors_recent'], $items->keys()->all());
        $this->assertSame([2, '/admin/shop/orders?preset=open'], [$items['orders_open']['count'], $items['orders_open']['link']]);
        $this->assertSame([1, '/admin/shop/products?preset=low_stock'], [$items['low_stock']['count'], $items['low_stock']['link']]);
        $this->assertSame([1, 'danger'], [$items['errors_recent']['count'], $items['errors_recent']['severity']]);
    }

    /**
     * @description The latest orders of the dashboard: the newest LIMIT orders (not the deleted
     *   ones) with only the columns shown - the name of the buyer as given for the order (else of
     *   the account), never the e-mail, the phone or the address (GDPR).
     * @input Orders-view only; LIMIT + 1 orders one hour apart (the newest with a snapshot "Eva
     *   Nová" and her e-mail and phone; the second of the account "Jan Malý" without a snapshot);
     *   a deleted newest one.
     * @output LIMIT items, newest first, the deleted one missing; keys id, order_number, buyer,
     *   status, payment_status, final_amount, created_at; buyer "Eva Nová" / "Jan Malý"; amount a
     *   number; no e-mail or phone anywhere in the answer.
     */
    public function test_latest_orders(): void
    {
        $this->signIn($this->userWith(['shop-orders-view']));
        $ids = [];
        for ($i = ShopDashboardController::LIMIT; $i >= 0; $i--) {
            $attributes = $i === 0 ? ['customer_first_name' => 'Eva', 'customer_last_name' => 'Nová', 'customer_email' => 'eva@example.com', 'customer_phone' => '+420 777 111 222', 'final_amount' => 1284.4] : [];
            $customer = $i === 1 ? $this->customer(['first_name' => 'Jan', 'last_name' => 'Malý', 'email' => 'jan@example.com', 'phone' => '+420 777 333 444']) : null;
            $order = $this->order($customer, $attributes);
            DB::table('shop_orders')->where('id', $order->id)->update(['created_at' => Carbon::now()->subHours($i + 1)]);
            $ids[] = $order->id;
        }
        $deleted = $this->order();
        $deleted->delete();

        $response = $this->getJson('/api/shop/dashboard/recent-orders')->assertOk();
        $data = $response->json('data');
        $this->assertSame(array_slice(array_reverse($ids), 0, ShopDashboardController::LIMIT), array_column($data, 'id'));
        $this->assertSame(['id', 'order_number', 'buyer', 'status', 'payment_status', 'final_amount', 'currency', 'created_at'], array_keys($data[0]));
        $this->assertSame(['Eva Nová', 1284.4], [$data[0]['buyer'], $data[0]['final_amount']]);
        $this->assertSame('Jan Malý', $data[1]['buyer']);
        foreach (['@example.com', '+420', 'Main 1'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
    }

    /**
     * @description The latest orders need the sign-in and the orders (the dashboard page alone is
     *   not enough).
     * @input No sign-in; then view-eshop + shop-view-dashboard.
     * @output 401; 403.
     */
    public function test_latest_orders_need_the_orders(): void
    {
        $this->getJson('/api/shop/dashboard/recent-orders')->assertUnauthorized();
        $this->signIn($this->userWith(['view-eshop', 'shop-view-dashboard']));
        $this->getJson('/api/shop/dashboard/recent-orders')->assertForbidden();
    }
}
