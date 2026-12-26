<?php

/**
 * @file GoodsReport.php
 * @path app/Apps/Shop/Services/GoodsReport.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Overviews of the goods: what sells best, what lies in the stock without a buyer, and what the stock is worth with the margin of every product.
 * @dependencies StockOverview, ShopDashboardSource (which orders count)
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class GoodsReport
{
    /** @var array<int, int> Days without a sale to choose from. */
    public const IDLE_DAYS = [30, 90, 180, 365];

    /**
     * @description Goods sold in a period, the most pieces first. Paid orders that were not canceled or returned, like the revenue of the dashboard; returned pieces
     *   are taken off. Amounts are with VAT after the discounts, every currency by itself.
     * @param string $from First day (of the installation).
     * @param string $to Last day.
     * @return array<int, array{name: string, variant: ?string, pieces: int, revenue: array<string, float>}>
     */
    public static function best(string $from, string $to): array
    {
        $kept = '(i.quantity - COALESCE(i.restocked_quantity, 0) - COALESCE(i.discarded_quantity, 0))';
        $rows = DB::table('shop_order_items as i')->join('shop_orders as o', 'o.id', '=', 'i.order_id')
            ->whereNull('o.deleted_at')->where('o.payment_status', 'paid')->whereNotIn('o.status', ShopDashboardSource::LOST_STATES)
            ->where('o.created_at', '>=', AppTime::installationDay($from))->where('o.created_at', '<', AppTime::installationDay($to)->copy()->addDay())
            ->groupBy('i.product_id', 'i.product_variant_id', 'o.currency')
            // The name of the last sale - the goods may have been renamed, or be gone.
            ->selectRaw("i.product_id, i.product_variant_id, o.currency, MAX(i.id) AS last_line, SUM({$kept}) AS pieces")
            ->selectRaw("SUM((i.total_price - COALESCE(i.discount_amount, 0)) * {$kept} / i.quantity) AS revenue")
            ->get();
        $names = DB::table('shop_order_items')->whereIn('id', $rows->pluck('last_line'))->get(['id', 'product_name', 'variant_name'])->keyBy('id');

        return $rows->groupBy(fn (object $row) => "{$row->product_id}-{$row->product_variant_id}")->map(fn (Collection $same) => [
            'name'    => (string) $names[$same->max('last_line')]->product_name,
            'variant' => $names[$same->max('last_line')]->variant_name,
            'pieces'  => (int) $same->sum('pieces'),
            'revenue' => $same->mapWithKeys(fn (object $row) => [$row->currency => round((float) $row->revenue, 2)])->sortKeys()->all(),
        ])->filter(fn (array $row) => $row['pieces'] > 0)->sortByDesc('pieces')->values()->all();
    }

    /**
     * @description Goods for sale nobody has bought for some time; what was added meanwhile is not idle yet.
     * @param int $days Days without a sale.
     * @param bool $seesCosts The account may see the purchase prices.
     * @return array<int, array{name: string, variant: ?string, pieces: int, last_sold: ?string, value: ?float}> The longest without a buyer first.
     */
    public static function idle(int $days, bool $seesCosts): array
    {
        $since = now()->subDays($days);
        $sold = DB::table('shop_order_items as si')->join('shop_orders as so', 'so.id', '=', 'si.order_id')->whereNull('so.deleted_at')->whereNotIn('so.status', ShopDashboardSource::LOST_STATES)
            ->whereColumn('si.product_id', 'shop_products.id')->whereRaw('COALESCE(si.product_variant_id, 0) = COALESCE(v.id, 0)')->selectRaw('MAX(so.created_at)');

        return self::goods()->whereRaw(StockOverview::AVAILABLE . ' > 0')->whereRaw('COALESCE(v.created_at, shop_products.created_at) < ?', [$since])->selectSub($sold, 'last_sold')->toBase()->get()
            ->filter(fn (object $row) => $row->last_sold === null || $row->last_sold < $since->toDateTimeString())
            ->sortBy([fn (object $a, object $b) => [$a->last_sold ?? '', $a->product_name] <=> [$b->last_sold ?? '', $b->product_name]])
            ->map(fn (object $row) => [
                'name' => $row->product_name, 'variant' => $row->variant_name, 'pieces' => (int) $row->available, 'last_sold' => AppTime::api($row->last_sold),
                'value' => $seesCosts && $row->cost !== null ? round((int) $row->available * (float) $row->cost, 2) : null,
            ])->values()->all();
    }

    /**
     * @description What lies in the stock (with the pieces set aside for orders) in purchase prices, and the margin of the present regular price. EUR without VAT.
     * @return array{rows: array<int, array{name: string, variant: ?string, pieces: int, cost: ?float, price: ?float, margin: ?float, margin_percent: ?float, value: ?float}>, pieces: int, value: float, sale_value: float, without_cost: int}
     */
    public static function value(): array
    {
        $rows = self::goods()->toBase()->get()->map(function (object $row): array {
            $pieces = (int) $row->available + (int) $row->reserved;
            [$cost, $price] = [$row->cost === null ? null : (float) $row->cost, $row->price === null ? null : (float) $row->price];
            $margin = $cost === null || $price === null ? null : round($price - $cost, 2);

            return [
                'name' => $row->product_name, 'variant' => $row->variant_name, 'pieces' => $pieces, 'cost' => $cost, 'price' => $price, 'margin' => $margin,
                'margin_percent' => $margin === null || $price <= 0 ? null : round($margin / $price * 100, 1), 'value' => $cost === null ? null : round($pieces * $cost, 2),
            ];
        })->filter(fn (array $row) => $row['pieces'] > 0)->sortByDesc('value')->values();

        return [
            'rows'   => $rows->all(),
            'pieces' => (int) $rows->sum('pieces'),
            'value'  => round((float) $rows->sum('value'), 2),
            'sale_value'   => round((float) $rows->sum(fn (array $row) => $row['pieces'] * ($row['price'] ?? 0)), 2),
            'without_cost' => $rows->whereNull('cost')->count(),
        ];
    }

    /** @description Rows of the stock with the purchase price and the regular price of a piece without VAT; a variant without its own has the ones of the product. */
    private static function goods(): Builder
    {
        // Who charges no VAT keeps the whole price.
        $price = ShopSiteSetting::first()->is_vat_payer ?? true ? 'price_eur_without_vat' : 'price_eur_with_vat';

        return StockOverview::query()
            ->leftJoin('shop_product_prices as vp', 'vp.variant_id', '=', 'v.id')
            ->leftJoin('shop_product_prices as pp', fn ($join) => $join->on('pp.product_id', '=', 'shop_products.id')->whereNull('pp.variant_id'))
            // Zero is what the form stores for an empty price - such goods have no known margin.
            ->selectRaw("COALESCE(NULLIF(vp.cost_price_eur, 0), NULLIF(pp.cost_price_eur, 0)) AS cost, COALESCE(vp.{$price}, pp.{$price}) AS price");
    }
}
