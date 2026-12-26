<?php

/**
 * @file OrderTotals.php
 * @path app/Apps/Shop/Support/OrderTotals.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The amounts of an order from its lines, discount, shipping and payment fee - the same
 *   calculation for the storefront, a manual order and an edited order, so one order cannot have
 *   two totals.
 * @note Prices are with VAT. The discount is rounded to cents and never exceeds the goods it applies to
 *   (it does not pay the shipping and cannot make the VAT negative).
 * @note Shipping and the payment fee are a part of the price of the goods (§ 36 (3) of the Czech VAT
 *   Act), so their VAT follows the goods: they are split between the VAT rates by the price of the
 *   goods. The order form of the administration (shared/order-totals.ts) calculates the same way.
 * @dependencies OrderPricing, ShopOrder, ShopOrderController.
 */

namespace App\Apps\Shop\Support;

/**
 * @description Pure calculation, no database. A line = {total: price of the line with VAT, vat_rate,
 *   discountable?: whether the discount applies to it (default yes)}.
 */
final class OrderTotals
{
    /**
     * @description Discount of a coupon rule on the given goods.
     * @param float $goods Price of the discounted goods with VAT.
     * @param string|null $type 'percent', 'fixed' or null (no discount).
     * @param float|int|string|null $value Percent or an amount.
     * @return float Rounded to cents, 0 … $goods.
     */
    public static function discount(float $goods, ?string $type, float|int|string|null $value): float
    {
        $discount = match ($type) {
            'percent' => $goods * (float) $value / 100,
            'fixed'   => (float) $value,
            default   => 0.0,
        };

        return round(min(max($discount, 0), $goods), 2);
    }

    /**
     * @description Price of the lines the discount applies to.
     * @param iterable<array{total: float|int|string, discountable?: bool}> $lines Order lines.
     * @return float
     */
    public static function discountable(iterable $lines): float
    {
        return round((float) collect($lines)->filter(fn (array $line) => $line['discountable'] ?? true)->sum(fn (array $line) => (float) $line['total']), 2);
    }

    /**
     * @description All amounts of the order.
     * @param iterable<array{total: float|int|string, vat_rate: float|int|string|null, discountable?: bool}> $lines Order lines.
     * @param float $discount Discount (see discount()); lowers only the lines it applies to, by the same share.
     * @param float $shipping Shipping price.
     * @param float $fee Fee of the payment.
     * @param bool $rounds Paid in cash with rounding to whole units (ShopPaymentMethod::rounds()); it changes no VAT.
     * @return array{total_amount: float, discount_amount: float, tax_amount: float, shipping_amount: float, payment_fee: float, rounding_amount: float, final_amount: float}
     */
    public static function of(iterable $lines, float $discount, float $shipping, float $fee = 0, bool $rounds = false): array
    {
        $lines = collect($lines)->values();
        $goods = round((float) $lines->sum(fn (array $line) => (float) $line['total']), 2);
        $discount = round(min(max($discount, 0), self::discountable($lines)), 2);
        $extras = round($shipping, 2) + round($fee, 2);
        $sum = round($goods - $discount + $extras, 2);
        $final = $rounds ? round($sum) : $sum;

        return [
            'total_amount'    => $goods,
            'discount_amount' => $discount,
            'tax_amount'      => round(array_sum(array_column(self::vat($lines, self::lineDiscounts($lines, $discount), $extras), 'vat')), 2),
            'shipping_amount' => round($shipping, 2),
            'payment_fee'     => round($fee, 2),
            'rounding_amount' => round($final - $sum, 2),
            'final_amount'    => $final,
        ];
    }

    /**
     * @description Shares of the discount by line in cents, together exactly the discount (the rest
     *   of the rounding goes to the last discounted line).
     * @param iterable<array{total: float|int|string, discountable?: bool}> $lines Order lines.
     * @param float $discount The whole discount.
     * @return array<int, float> In the order of the lines.
     */
    public static function lineDiscounts(iterable $lines, float $discount): array
    {
        $lines = collect($lines)->values();
        $goods = self::discountable($lines);
        $shares = $lines->map(fn (array $line) => $goods > 0 && ($line['discountable'] ?? true) ? round($discount * (float) $line['total'] / $goods, 2) : 0.0)->all();
        $last = $lines->keys()->filter(fn (int $i) => ($lines[$i]['discountable'] ?? true) && (float) $lines[$i]['total'] > 0)->last();
        if ($last !== null) {
            $shares[$last] = round($shares[$last] + $discount - array_sum($shares), 2);
        }

        return $shares;
    }

    /**
     * @description VAT of the order by rate, with the shipping and the fee split between the rates by the
     *   discounted price of the goods (goods for free: by their full price).
     * @param iterable<array{total: float|int|string, vat_rate: float|int|string|null}> $lines Order lines.
     * @param array<int, float> $discounts Discounts of the lines (lineDiscounts()).
     * @param float $extras Shipping + fee of the payment.
     * @return array<int, array{rate: float, base: float, vat: float}> The highest rate first; base + vat = the price.
     */
    public static function vat(iterable $lines, array $discounts, float $extras): array
    {
        $paid = $full = [];
        foreach (collect($lines)->values() as $i => $line) {
            $rate = (string) (float) ($line['vat_rate'] ?? 21);
            $paid[$rate] = ($paid[$rate] ?? 0) + (float) $line['total'] - (float) ($discounts[$i] ?? 0);
            $full[$rate] = ($full[$rate] ?? 0) + (float) $line['total'];
        }
        krsort($paid, SORT_NUMERIC);
        $shares = self::split($extras, array_sum($paid) > 0 ? $paid : $full);

        $result = [];
        foreach ($paid as $rate => $goods) {
            $result[] = ['rate' => (float) $rate] + self::inside($goods + $shares[$rate], (float) $rate);
        }

        return $result;
    }

    /**
     * @description Splits an amount by weights; the rest of the rounding goes to the last one.
     * @param float $amount Amount to split.
     * @param array<array-key, float> $weights Weights by key.
     * @return array<array-key, float> Shares by the same keys, together exactly the amount.
     */
    public static function split(float $amount, array $weights): array
    {
        $sum = array_sum($weights);
        $left = round($amount, 2);
        $last = array_key_last($weights);
        $shares = [];
        foreach ($weights as $key => $weight) {
            $shares[$key] = $key === $last ? $left : round($sum != 0 ? $amount * $weight / $sum : 0, 2);
            $left = round($left - $shares[$key], 2);
        }

        return $shares;
    }

    /**
     * @description VAT inside a price.
     * @param float $price Price with VAT.
     * @param float $rate Rate in percent.
     * @return array{base: float, vat: float}
     */
    public static function inside(float $price, float $rate): array
    {
        $price = round($price, 2);
        $vat = round($price * $rate / (100 + $rate), 2);

        return ['base' => round($price - $vat, 2), 'vat' => $vat];
    }
}
