<?php

/**
 * @file app/Apps/Shop/Services/SalePrices.php
 * @path Discounts of goods by the Czech Consumer Protection Act (Section 12a of Act No. 634/1992 Coll., Directive 98/6/EC Art. 6a): records every price the goods are offered for and finds the lowest one of the 30 days before the discount. When a discount grows step by step, the 30 days before its first step count.
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description ShopPriceLog, ShopProductPrice
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopPriceLog;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Support\Currencies;
use Illuminate\Support\Carbon;

final class SalePrices
{
    /** @description Days before a discount whose lowest price is shown. */
    public const DAYS = 30;

    /** @description A price offered for a shorter time (seconds) is the middle of one saving, not an offer. */
    private const SAVING = 60;

    /**
     * @description Records the prices when they or the offer changed, and finds the lowest price before the discount again.
     * @param ShopProductPrice $row Saved prices of a product or a variant.
     * @return void
     */
    public static function record(ShopProductPrice $row): void
    {
        $product = ShopProduct::withTrashed()->find($row->product_id);
        if (! $product || $row->price_eur_with_vat === null) {
            return;
        }
        $state = [
            'offered'     => (bool) $product->is_active && ! $product->trashed(),
            'prices'      => [Currencies::BASE => (float) $row->price_eur_with_vat] + ($row->currency_prices ?? []),
            'sale_prices' => array_filter([Currencies::BASE => $row->sale_price_eur] + ($row->sale_currency_prices ?? []), fn ($price) => $price !== null) ?: null,
            'sale_from'   => $row->sale_from,
            'sale_to'     => $row->sale_to,
        ];
        $last = self::log($row)->reorder()->orderByDesc('valid_from')->orderByDesc('id')->first();
        $comparable = fn (ShopPriceLog $entry) => [$entry->offered, $entry->prices, $entry->sale_prices, (string) $entry->sale_from, (string) $entry->sale_to];
        if (! $last || $comparable($last) != $comparable((new ShopPriceLog())->forceFill($state))) {
            ShopPriceLog::create($state + ['product_id' => $row->product_id, 'variant_id' => $row->variant_id, 'valid_from' => now()]);
        }

        $reference = self::references($row);
        if ($reference != $row->sale_reference) {
            $row->forceFill(['sale_reference' => $reference])->saveQuietly();
        }
    }

    /**
     * @description The goods were switched on or off, deleted or restored: their prices stop or start being offered.
     * @param ShopProduct $product Product.
     * @return void
     */
    public static function followProduct(ShopProduct $product): void
    {
        ShopProductPrice::where('product_id', $product->id)->get()->each(fn (ShopProductPrice $row) => self::record($row));
    }

    /**
     * @description Lowest price before the discount in every currency with a sale price.
     * @param ShopProductPrice $row Prices.
     * @return array<string, float>|null Null = no sale, or the goods were not offered before it.
     */
    private static function references(ShopProductPrice $row): ?array
    {
        $entries = self::log($row)->get()->all();
        $start = Carbon::now()->max($row->sale_from ?? Carbon::now());
        $found = [];
        foreach (array_keys(end($entries)?->sale_prices ?? []) as $currency) {
            $lowest = $row->sale_to !== null && $row->sale_to->lte($start) ? null : self::lowestBefore($entries, $currency, $start);
            if ($lowest !== null) {
                $found[$currency] = $lowest;
            }
        }

        return $found ?: null;
    }

    /**
     * @description Lowest price of the 30 days before the discount that applies at a moment.
     * @param array<int, ShopPriceLog> $entries Entries from the oldest one.
     * @param string $currency Currency.
     * @param Carbon $moment A moment of the discount (now, or its future start).
     * @return float|null Null = the goods were not offered before.
     */
    private static function lowestBefore(array $entries, string $currency, Carbon $moment): ?float
    {
        $parts = self::parts($entries, $currency, $moment);
        // Back to the first step of the discount: each step before was on sale for the same or a higher price.
        $since = $moment;
        $price = end($entries)->sale_prices[$currency];
        while ($parts && end($parts)['sale'] && end($parts)['price'] >= $price) {
            ['from' => $since, 'price' => $price] = array_pop($parts);
        }
        $oldest = $since->copy()->subDays(self::DAYS);
        $prices = array_column(array_filter($parts, fn (array $part) => $part['to']->gt($oldest)), 'price');

        return $prices ? (float) min($prices) : null;
    }

    /**
     * @description Times the goods were offered with the price of each of them.
     * @param array<int, ShopPriceLog> $entries Entries from the oldest one.
     * @param string $currency Currency.
     * @param Carbon $until End of the last one.
     * @return array<int, array{from: Carbon, to: Carbon, price: float, sale: bool}>
     */
    private static function parts(array $entries, string $currency, Carbon $until): array
    {
        $parts = [];
        foreach ($entries as $i => $entry) {
            [$from, $to] = [$entry->valid_from, ($entries[$i + 1] ?? null)?->valid_from->min($until) ?? $until];
            if (! $entry->offered || ! isset($entry->prices[$currency])) {
                continue;
            }
            // The sale may start or end in the middle, without any change of the record.
            $cuts = array_filter([$entry->sale_from, $entry->sale_to], fn (?Carbon $cut) => $cut?->gt($from) && $cut->lt($to));
            foreach ([...array_values($cuts), $to] as $end) {
                if ($from->diffInSeconds($end, false) >= self::SAVING) {
                    $sale = isset($entry->sale_prices[$currency]) && ($entry->sale_from === null || $entry->sale_from->lte($from)) && ($entry->sale_to === null || $entry->sale_to->gt($from));
                    $parts[] = ['from' => $from, 'to' => $end, 'price' => (float) ($sale ? $entry->sale_prices[$currency] : $entry->prices[$currency]), 'sale' => $sale];
                }
                $from = $end;
            }
        }

        return $parts;
    }

    /**
     * @description Record of the prices of one product or variant, from the oldest entry.
     * @param ShopProductPrice $row Prices.
     * @return \Illuminate\Database\Eloquent\Builder<ShopPriceLog>
     */
    private static function log(ShopProductPrice $row)
    {
        return ShopPriceLog::where('product_id', $row->product_id)->where('variant_id', $row->variant_id)->orderBy('valid_from')->orderBy('id');
    }
}
