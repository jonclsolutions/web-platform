<?php

/**
 * @file SalesAbroad.php
 * @path app/Apps/Shop/Services/SalesAbroad.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sales to the other EU countries in a calendar year without VAT, by currency - for watching the
 *   yearly limit of 10 000 EUR above which the VAT of the country of the customer applies
 *   (Art. 59c of Directive 2006/112/EC, § 8 of the Czech VAT act).
 * @note Counts orders that were not cancelled / returned, without a pickup in the own shop. Sales outside this
 *   e-shop and digital services count into the limit too, but the shop does not know them.
 * @dependencies ShopOrder, ShopShippingMethod, App\Support\Time\AppTime
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Support\CountryVat;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;

final class SalesAbroad
{
    /** @description Yearly limit in EUR without VAT, for the whole business. */
    public const LIMIT = 10000;

    /**
     * @description This year and the last one - the limit looks at both.
     * @return array{limit: int, years: array<int, array{year: int, amounts: array<string, float>}>} The newest year first.
     */
    public static function overview(): array
    {
        $year = Carbon::now(AppTime::displayZone())->year;

        return ['limit' => self::LIMIT, 'years' => array_map(fn (int $y) => ['year' => $y, 'amounts' => (object) self::of($y)], [$year, $year - 1])];
    }

    /**
     * @description Sales of one year.
     * @param int $year Calendar year of the installation.
     * @return array<string, float> Amounts without VAT by currency.
     */
    private static function of(int $year): array
    {
        $start = Carbon::create($year, 1, 1, 0, 0, 0, AppTime::displayZone());

        return ShopOrder::query()
            ->whereIn('shipping_country', array_keys(CountryVat::STANDARD))
            ->whereNotIn('status', ShopOrder::STOCK_RELEASED_STATUSES)
            ->where('created_at', '>=', $start->copy()->utc())->where('created_at', '<', $start->copy()->addYear()->utc())
            ->where(fn ($query) => $query->whereNull('shipping_method_id')
                ->orWhereNotIn('shipping_method_id', ShopShippingMethod::withTrashed()->where('shipping_type', 'store')->select('id')))
            ->groupBy('currency')->orderBy('currency')->selectRaw('currency, SUM(final_amount - tax_amount) AS amount')
            ->toBase()->pluck('amount', 'currency')->map(fn ($amount) => round((float) $amount, 2))->all();
    }
}
