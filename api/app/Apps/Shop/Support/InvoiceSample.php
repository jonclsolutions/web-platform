<?php

/**
 * @file InvoiceSample.php
 * @path app/Apps/Shop/Support/InvoiceSample.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A made-up invoice for the preview in the settings: goods in a sale, a coupon, shipping. It is never stored.
 * @dependencies ShopOrder and its lines (not stored), InvoiceContent
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Services\InvoiceContent;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;

final class InvoiceSample
{
    /**
     * @description The sample with the present settings and company.
     * @param InvoiceSettings $settings Settings.
     * @return ShopInvoice Not stored.
     */
    public static function make(InvoiceSettings $settings): ShopInvoice
    {
        $today = Carbon::parse(AppTime::display(now(), 'Y-m-d'));
        $item = fn (string $name, int $pieces, float $price, ?float $regular = null) => (new ShopOrderItem())->forceFill([
            'product_id' => 0, 'product_name' => $name, 'quantity' => $pieces, 'unit_price' => $price, 'regular_price' => $regular, 'total_price' => $pieces * $price, 'vat_rate' => 21,
        ]);
        $items = collect([$item('Ukázkové zboží', 2, 250), $item('Ukázkové zboží v akci', 1, 400, 500)]);
        $totals = OrderTotals::of($items->map(fn (ShopOrderItem $line) => ['total' => (float) $line->total_price, 'vat_rate' => 21]), 90, 99);
        $order = (new ShopOrder())->forceFill([
            'order_number' => $today->format('Ym') . '0001', 'lang' => 'cz', 'currency' => 'CZK', 'vat_country' => CountryVat::HOME, 'without_vat' => !$settings->vatPayer, 'status' => 'shipped', 'payment_status' => 'pending',
            'customer_first_name' => 'Jana', 'customer_last_name' => 'Ukázková', 'customer_company' => 'Ukázková firma s.r.o.', 'customer_ico' => '00000000', 'customer_dic' => 'CZ00000000',
            'shipping_address' => 'Příkladná 2', 'shipping_city' => 'Brno', 'shipping_postal_code' => '602 00', 'shipping_country' => 'CZ', 'discount_type' => 'percent', 'discount_value' => 10, ...$totals,
        ]);
        $order->setRelation('items', $items)->setRelation('customer', null)->setRelation('coupon', (new ShopCoupon())->forceFill(['code' => 'VZOR10']))
            ->setRelation('shippingMethod', (new ShopShippingMethod())->forceFill(['name' => 'Kurýr']))->setRelation('paymentMethod', (new ShopPaymentMethod())->forceFill(['name' => 'Dobírka', 'code' => ShopPaymentMethod::FEE_CODES[0]]));
        $gross = (float) $totals['final_amount'];
        $data = InvoiceContent::of($order, $settings, ShopInvoice::INVOICE, ['rates' => [$settings->vatPayer ? 21 : 0 => ['gross' => $gross] + OrderTotals::inside($gross, $settings->vatPayer ? 21 : 0)], 'rounding' => 0.0, 'total' => $gross], collect(), null);

        return (new ShopInvoice())->forceFill([
            'kind' => ShopInvoice::INVOICE, 'number' => $settings->numberOf(ShopInvoice::INVOICE, $today->format('Y'), InvoiceSettings::next($today->format('Y'))[ShopInvoice::INVOICE]),
            'issued_on' => $today, 'supplied_on' => $today, 'due_on' => $today->copy()->addDays((int) $settings->get('due_days')), 'currency' => 'CZK', 'total' => $gross, 'data' => $data,
        ]);
    }
}
