<?php

/**
 * @file OrderTotalsTest.php
 * @path api/tests/Apps/Shop/Unit/OrderTotalsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The shared calculation of the amounts of an order (OrderTotals): discount rules and
 *   their limits, VAT of mixed rates incl. 0 %, rounding to cents.
 * @dependencies OrderTotals.
 */

namespace Tests\Apps\Shop\Unit;

use App\Apps\Shop\Support\OrderTotals;
use PHPUnit\Framework\TestCase;

/**
 * @description Pure calculation - no application needed.
 */
class OrderTotalsTest extends TestCase
{
    /**
     * @description The discount follows its rule, is rounded to cents and stays between 0 and the
     *   price of the goods.
     * @input 10.05 with 15 %; 100 with fixed 30 / 500; 100 with 150 %; no rule; a negative value.
     * @output 1.51; 30 / 100; 100; 0; 0.
     */
    public function test_discount(): void
    {
        $this->assertSame(1.51, OrderTotals::discount(10.05, 'percent', '15.00'));
        $this->assertSame([30.0, 100.0], [OrderTotals::discount(100, 'fixed', 30), OrderTotals::discount(100, 'fixed', 500)]);
        $this->assertSame([100.0, 0.0, 0.0], [OrderTotals::discount(100, 'percent', 150), OrderTotals::discount(100, null, 10), OrderTotals::discount(100, 'fixed', -5)]);
    }

    /**
     * @description The discount lowers every line by the same share; the VAT is taken from the
     *   lowered lines by their own rates; the shipping and the fee follow the goods (their VAT is
     *   split by the price of the goods, O-11).
     * @input 121 at 21 %, 112 at 12 %, 67 at 0 %; discount 30 (10 %), shipping 4.99, fee 1; the same in cash and with shipping 5.40; no lines.
     * @output goods 300, final 275.99; VAT of (108.90 + 2.42), (100.80 + 2.24), (60.30 + 1.33) by rate; 276 with +0.01 and −0.40; zeros + shipping.
     */
    public function test_amounts_of_mixed_vat_rates(): void
    {
        $lines = [['total' => '121.00', 'vat_rate' => '21.00'], ['total' => 112, 'vat_rate' => 12], ['total' => 67, 'vat_rate' => 0]];
        $this->assertSame(
            ['total_amount' => 300.0, 'discount_amount' => 30.0, 'tax_amount' => 30.36, 'shipping_amount' => 4.99, 'payment_fee' => 1.0, 'rounding_amount' => 0.0, 'final_amount' => 275.99],
            OrderTotals::of($lines, 30, 4.99, 1)
        );
        // Cash: up and down to the nearest whole unit, the VAT stays.
        $cash = OrderTotals::of($lines, 30, 4.99, 1, true);
        $this->assertSame([30.36, 0.01, 276.0], [$cash['tax_amount'], $cash['rounding_amount'], $cash['final_amount']]);
        $this->assertSame([-0.4, 276.0], array_values(array_intersect_key(OrderTotals::of($lines, 30, 5.40, 1, true), array_flip(['rounding_amount', 'final_amount']))));
        $vat = OrderTotals::vat($lines, OrderTotals::lineDiscounts($lines, 30), 5.99);
        $this->assertSame([['rate' => 21.0, 'base' => 92.0, 'vat' => 19.32], ['rate' => 12.0, 'base' => 92.0, 'vat' => 11.04], ['rate' => 0.0, 'base' => 61.63, 'vat' => 0.0]], $vat);
        $this->assertEqualsWithDelta(275.99, array_sum(array_column($vat, 'base')) + array_sum(array_column($vat, 'vat')), 0.001);
        $this->assertSame([0.0, 0.0, 5.0], array_values(array_intersect_key(OrderTotals::of([], 10, 5), array_flip(['total_amount', 'discount_amount', 'final_amount']))));
    }

    /**
     * @description A discount for some goods lowers only their lines; the shares give exactly the
     *   discount; goods for free leave the VAT of the shipping split by their full price.
     * @input 10 (discounted), 20 (not), 10 + 10 (discounted), discount 10; the same goods all for free, shipping 6.
     * @output shares 3.33 / 0 / 3.33 / 3.34; discount limited to the discounted 30; VAT of the shipping at both rates.
     */
    public function test_discount_of_chosen_goods(): void
    {
        $line = fn (float $total, bool $discountable = true, int $rate = 21) => ['total' => $total, 'vat_rate' => $rate, 'discountable' => $discountable];
        $lines = [$line(10), $line(20, false), $line(10), $line(10)];
        $this->assertSame([3.33, 0.0, 3.33, 3.34], OrderTotals::lineDiscounts($lines, 10));
        $this->assertSame([30.0, 30.0], [OrderTotals::discountable($lines), OrderTotals::of($lines, 99, 0)['discount_amount']]);

        $free = [$line(20), $line(10, true, 12)];
        $this->assertSame([['rate' => 21.0, 'base' => 3.31, 'vat' => 0.69], ['rate' => 12.0, 'base' => 1.79, 'vat' => 0.21]], OrderTotals::vat($free, OrderTotals::lineDiscounts($free, 30), 6));
    }
}
