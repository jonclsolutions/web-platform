<?php
/**
 * @file ShopDashboardSource.php
 * @path app/Apps/Shop/Services/ShopDashboardSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of the e-shop (admin: shop/dashboard, shared endpoints
 *   core/dashboard/trends|attention with module=shop) - unlike the other dashboards it shows
 *   money: the sales are summed in the database, never loaded order by order.
 *   Metrics over time (the nodes and the chart) in three sections:
 *   - sales: revenue (the final amounts of the paid orders that were not cancelled or returned -
 *     REVENUE rule, the same as the earlier dashboard), orders (all of them, with the filter of
 *     their state), the average order (revenue / its orders, per bucket) and the cancelled or
 *     returned orders - all by the day the order was made;
 *   - customers: new customer accounts (with the number of all);
 *   - operation: changes, rows and errors of the shop log (AppLogMetrics).
 *   Attention: orders waiting for processing and active products with low stock (the list
 *   presets `open` / `low_stock` - the same records as the reminders of the calendar), texts of
 *   the e-shop missing in an active language and errors of the shop log of the last day.
 * @note The amounts are in the default currency of the e-shop, sales in other currencies apart.
 * @dependencies DashboardContext, AppLogMetrics, ShopOrder, ShopCustomer, ShopProduct, ShopLog,
 *   MissingTranslations, MissingPageTitles.
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Support\Currencies;
use App\Services\Dashboard\AppLogMetrics;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\DashboardSource;
use App\Support\I18n\MissingPageTitles;
use App\Support\I18n\MissingTranslations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ShopDashboardSource implements DashboardSource
{
    /** @description View permission of the orders. */
    public const ORDERS_PERMISSION = 'shop-orders-view';

    /** @description View permission of the shop log. */
    public const LOGS_PERMISSION = 'shop-view-logs';

    /** @description Admin page of the shop log. */
    public const LOGS_PAGE = '/admin/shop/logs';

    /** @description Filter of the orders by their state. */
    public const STATUS_FILTER = 'order_status';

    /** @description States of an order that end it without a sale. */
    public const LOST_STATES = ['canceled', 'returned'];

    /** @description See DashboardSource::trends(). */
    public function trends(DashboardContext $dashboard): array
    {
        $metrics = [];
        if ($dashboard->can(self::ORDERS_PERMISSION)) {
            // Amounts of different currencies are never added together: the main values are in the default
            // currency, every other one with sales has its own revenue.
            $currency = Currencies::shown()[0];
            // Money the shop really has: returned parts are taken off, a difference still to be paid is not there yet.
            $received = DB::raw('COALESCE(paid_amount, final_amount) - refunded_amount');
            $sales = fn (string $code) => self::revenueOrders()->where('currency', $code);
            $revenue = $dashboard->range()->sumSeries($sales($currency), 'created_at', $received);
            $paidOrders = $dashboard->range()->series($sales($currency), 'created_at');
            $metrics[] = $dashboard->derived('revenue', $revenue, 'up_good', 'sales', $currency);
            foreach (self::revenueOrders()->where('currency', '!=', $currency)->distinct()->orderBy('currency')->pluck('currency') as $other) {
                $metrics[] = $dashboard->derived('revenue_' . strtolower($other), $dashboard->range()->sumSeries($sales($other), 'created_at', $received), 'up_good', 'sales', $other);
            }
            $metrics[] = $dashboard->trend('orders', ShopOrder::query(), tone: 'up_good', group: 'sales',
                filterBy: ['key' => self::STATUS_FILTER, 'column' => 'status']);
            $metrics[] = $dashboard->derived('avg_order', DashboardContext::average($revenue, $paidOrders), 'up_good', 'sales', $currency);
            $metrics[] = $dashboard->trend('lost_orders', ShopOrder::query()->whereIn('status', self::LOST_STATES), tone: 'up_bad', group: 'sales');
        }
        if ($dashboard->can('shop-customers-view')) {
            $metrics[] = $dashboard->trend('customers', ShopCustomer::query(), tone: 'up_good', total: ShopCustomer::query()->count(), group: 'customers');
        }

        return [...$metrics, ...AppLogMetrics::trends($dashboard, ShopLog::class, self::LOGS_PERMISSION)];
    }

    /** @description See DashboardSource::attention(). */
    public function attention(DashboardContext $dashboard): array
    {
        $items = [];
        if ($dashboard->can(self::ORDERS_PERMISSION)) {
            $items[] = $dashboard->attention('orders_open', ShopOrder::query()->awaitingProcessing()->count(), '/admin/shop/orders?preset=open');
        }
        if ($dashboard->can(self::ORDERS_PERMISSION)) {
            $items[] = $dashboard->attention('orders_held_unpaid', ShopOrder::query()->heldUnpaid()->count(), '/admin/shop/orders?preset=held_unpaid');
            $items[] = $dashboard->attention('orders_sent_unpaid', ShopOrder::query()->sentUnpaid()->count(), '/admin/shop/orders?preset=sent_unpaid');
            $items[] = $dashboard->attention('orders_to_settle', ShopOrder::query()->toSettle()->count(), '/admin/shop/orders?preset=to_settle');
        }
        if ($dashboard->can('shop-products-view')) {
            $items[] = $dashboard->attention('low_stock', ShopProduct::query()->where('is_active', true)->lowStock()->count(), '/admin/shop/products?preset=low_stock');
        }
        if ($dashboard->can('shop-edit-eshop-update')) {
            $missing = array_sum(MissingTranslations::byLanguage('shop')) + array_sum(MissingPageTitles::byLanguage('shop'));
            $items[] = $dashboard->attention('texts_missing', $missing, '/admin/shop/edit-eshop', 'info');
        }
        $items[] = AppLogMetrics::recentErrors($dashboard, ShopLog::class, self::LOGS_PERMISSION, self::LOGS_PAGE);

        return $items;
    }

    /**
     * @description Orders that count as revenue: paid and not cancelled or returned (a paid order
     *   still on its way is already collected money).
     * @return Builder
     */
    public static function revenueOrders(): Builder
    {
        return ShopOrder::query()->where('payment_status', 'paid')->whereNotIn('status', self::LOST_STATES);
    }
}
