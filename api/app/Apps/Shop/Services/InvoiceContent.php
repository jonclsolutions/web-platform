<?php

/**
 * @file InvoiceContent.php
 * @path app/Apps/Shop/Services/InvoiceContent.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Everything printed on a document of an order, as it is at the moment of the issue: the seller, the customer, the lines with the discounts, the VAT
 *   by rate and the documents before it. Stored with the document (shop_invoices.data).
 * @dependencies ShopOrder, OrderTotals, InvoiceSettings, SiteSetting (the company)
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Apps\Shop\Support\OrderTotals;
use App\Models\Legal\SiteSetting;
use Illuminate\Support\Collection;

final class InvoiceContent
{
    /**
     * @description The content of a document.
     * @param ShopOrder $order The order with its lines, methods, coupon and customer.
     * @param InvoiceSettings $settings Settings.
     * @param string $kind Kind of ShopInvoice.
     * @param array{rates: array<array-key, array{gross: float, base: float, vat: float}>, rounding: float, total: float} $amounts What the document adds.
     * @param Collection<int, ShopInvoice> $before Documents it follows.
     * @param string|null $reason Reason of a correction.
     * @param array<string, mixed>|null $czk Amounts in CZK (InvoiceMoney) of a document in another currency.
     * @return array<string, mixed>
     */
    public static function of(ShopOrder $order, InvoiceSettings $settings, string $kind, array $amounts, Collection $before, ?string $reason, ?array $czk = null): array
    {
        $isInvoice = $kind === ShopInvoice::INVOICE;
        $toPay = $isInvoice && $order->payment_status !== 'paid' ? max(0.0, $amounts['total']) : 0.0;

        return [
            'lang'         => $order->lang ?: 'cz',
            'without_vat'  => (bool) $order->without_vat,
            // VAT of another country is paid through the one stop shop.
            'oss_country'  => !$order->without_vat && $order->vat_country !== CountryVat::HOME ? $order->vat_country : null,
            'order_number' => $order->order_number,
            'seller'       => self::seller($settings, (bool) $order->without_vat),
            'buyer'        => self::buyer($order),
            'delivery'     => self::delivery($order),
            'rows'         => $isInvoice ? self::adjusted(self::rows($order), $amounts['rates'], $before) : [],
            'vat'          => collect($amounts['rates'])->map(fn (array $row, int|string $rate) => ['rate' => (float) $rate] + $row)->values()->all(),
            'czk'          => $czk,
            'rounding'     => $amounts['rounding'],
            // Documents about received payments the invoice takes off, or the ones a correction is about.
            'before'       => $before->map(fn (ShopInvoice $document) => ['number' => $document->number, 'kind' => $document->kind, 'total' => (float) $document->total])->values()->all(),
            'price'        => $isInvoice ? round($amounts['total'] + $before->sum(fn (ShopInvoice $document) => (float) $document->total), 2) : null,
            'reason'       => $reason,
            'to_pay'       => $toPay,
            'paid'         => $order->payment_status === 'paid',
            'payment'      => $order->paymentMethod?->textIn('name', $order->lang),
            'payment_code' => $order->paymentMethod?->code,
            'at_handover'  => OrderProgress::isPaidAtHandover($order),
            'bank'         => $toPay > 0 ? ($order->paymentMethod?->paymentDetails($order) ?? []) : [],
            'issued_by'    => $settings->get('issued_by'),
            'note'         => $settings->get('note'),
            'logo'         => $settings->get('show_logo') ? SiteSetting::first()?->logo_path : null,
        ];
    }

    /**
     * @description The lines with what was returned before the invoice was issued, so they add up to its price.
     * @param array<int, array<string, mixed>> $rows Lines of the order.
     * @param array<array-key, array{gross: float, base: float, vat: float}> $rates What the invoice adds.
     * @param Collection<int, ShopInvoice> $before Documents before it.
     * @return array<int, array<string, mixed>>
     */
    private static function adjusted(array $rows, array $rates, Collection $before): array
    {
        $missing = array_map(fn (array $row) => $row['gross'], $rates);
        foreach ($before->flatMap(fn (ShopInvoice $document) => $document->data['vat']) as $row) {
            $missing[(string) $row['rate']] = ($missing[(string) $row['rate']] ?? 0) + $row['gross'];
        }
        foreach ($rows as $row) {
            if ($row['rate'] !== null) {
                $missing[(string) $row['rate']] = ($missing[(string) $row['rate']] ?? 0) - $row['total'];
            }
        }
        foreach ($missing as $rate => $amount) {
            if (abs($amount) >= 0.005) {
                $rows[] = self::row('adjustment', (float) $rate, 1, round($amount, 2), round($amount, 2));
            }
        }

        return $rows;
    }

    /**
     * @description Lines of the invoice. A discount of the order, the shipping and the fee are split between the VAT rates the same way as in the order.
     * @param ShopOrder $order The order with its lines and coupon.
     * @return array<int, array{type: string, name: ?string, variant: ?string, code: ?string, percent: ?float, quantity: int, unit: float, unit_net: float, regular: ?float, rate: ?float, net: float, total: float}>
     *   type: goods | discount | shipping | fee | rounding (no VAT, rate null) | adjustment (money returned before the invoice); prices with VAT, *net without it.
     */
    public static function rows(ShopOrder $order): array
    {
        $rateOf = fn (array $line): float => $order->without_vat ? 0.0 : $line['vat_rate'];
        $lines = $order->pricedLines();
        $discounts = OrderTotals::lineDiscounts($lines, (float) $order->discount_amount);
        $rows = $full = $off = [];
        foreach ($order->items->values() as $i => $item) {
            $rate = $rateOf($lines[$i]);
            $total = (float) $item->total_price;
            $full[(string) $rate] = ($full[(string) $rate] ?? 0) + $total;
            $off[(string) $rate] = ($off[(string) $rate] ?? 0) + $discounts[$i];
            $regular = $item->regular_price === null || (float) $item->regular_price <= (float) $item->unit_price ? null : (float) $item->regular_price;
            $rows[] = self::row('goods', $rate, (int) $item->quantity, (float) $item->unit_price, $total, ['name' => $item->buyerName(), 'variant' => $item->buyerVariant(), 'regular' => $regular]);
        }
        krsort($full, SORT_NUMERIC);
        foreach ($full as $rate => $goods) {
            if ($off[$rate] > 0) {
                $rows[] = self::row('discount', (float) $rate, 1, -round($off[$rate], 2), -round($off[$rate], 2), [
                    'code' => $order->coupon?->code, 'percent' => $order->discount_type === 'percent' ? (float) $order->discount_value : null,
                ]);
            }
        }
        $paid = array_map(fn (int|string $rate) => $full[$rate] - $off[$rate], array_combine(array_keys($full), array_keys($full)));
        $weights = array_sum($paid) > 0 ? $paid : $full;
        // Split together, as the VAT of the order counts them, so not a cent differs.
        $shares = OrderTotals::split((float) $order->shipping_amount + (float) $order->payment_fee, $weights);
        $shipping = (float) $order->payment_fee > 0 ? OrderTotals::split((float) $order->shipping_amount, $weights) : $shares;
        $name = $order->shippingMethod?->textIn('name', $order->lang);
        foreach (['shipping' => $shipping, 'fee' => array_map(fn (int|string $rate) => round($shares[$rate] - $shipping[$rate], 2), array_combine(array_keys($shares), array_keys($shares)))] as $type => $parts) {
            foreach ($parts as $rate => $price) {
                if ($price != 0) {
                    $rows[] = self::row($type, (float) $rate, 1, $price, $price, ['name' => $type === 'shipping' ? $name : $order->paymentMethod?->textIn('name', $order->lang)]);
                }
            }
        }
        if ((float) $order->rounding_amount != 0) {
            $rows[] = ['rate' => null] + self::row('rounding', 0, 1, (float) $order->rounding_amount, (float) $order->rounding_amount);
        }

        return $rows;
    }

    /**
     * @description One line.
     * @param string $type Type.
     * @param float $rate VAT rate.
     * @param int $quantity Pieces.
     * @param float $unit Price of one piece with VAT.
     * @param float $total Price of the line with VAT.
     * @param array<string, mixed> $more name, variant, regular, code, percent.
     * @return array<string, mixed>
     */
    private static function row(string $type, float $rate, int $quantity, float $unit, float $total, array $more = []): array
    {
        return $more + [
            'type' => $type, 'name' => null, 'variant' => null, 'code' => null, 'percent' => null, 'regular' => null, 'quantity' => $quantity, 'rate' => $rate,
            'unit' => $unit, 'unit_net' => OrderTotals::inside($unit, $rate)['base'], 'net' => OrderTotals::inside($total, $rate)['base'], 'total' => round($total, 2),
        ];
    }

    /**
     * @description The seller as he is now.
     * @param InvoiceSettings $settings Settings (the register entry).
     * @param bool $withoutVat The order was sold by no VAT payer.
     * @return array<string, ?string>
     */
    private static function seller(InvoiceSettings $settings, bool $withoutVat): array
    {
        $company = SiteSetting::first();

        return [
            'name' => $company?->company_name, 'address' => $company?->address, 'ico' => $company?->ico, 'dic' => $withoutVat ? null : $company?->dic,
            'register' => $settings->get('register'), 'email' => $company?->contact_email, 'phone' => $company?->isFieldHidden('contact_phone') ? null : $company?->contact_phone,
        ];
    }

    /**
     * @description Who the document is for: the company when there is one, else the person.
     * @param ShopOrder $order The order.
     * @return array<string, ?string>
     */
    private static function buyer(ShopOrder $order): array
    {
        $contact = $order->contact();
        $addresses = $order->addresses();

        return ['name' => $contact['company'] ?: $contact['full_name'], 'person' => $contact['company'] ? $contact['full_name'] : null, 'ico' => $contact['ico'], 'dic' => $contact['dic']]
            + ($addresses['billing'] ?? $addresses['delivery'] ?? []);
    }

    /** @description Where the goods go, when it is another place than the address of the customer. @return array<string, ?string>|null */
    private static function delivery(ShopOrder $order): ?array
    {
        $addresses = $order->addresses();

        return $order->pickup_point ? ['address' => $order->pickup_point] : ($addresses['billing'] && $addresses['delivery'] ? $addresses['delivery'] : null);
    }
}
