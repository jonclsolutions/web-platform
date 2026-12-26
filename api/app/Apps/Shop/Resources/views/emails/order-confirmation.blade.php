{{--
    @file order-confirmation.blade.php
    @path app/Apps/Shop/Resources/views/emails/order-confirmation.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Confirmation of an e-shop order (ShopOrderConfirmation; also its new form after a change), same look as the other
    confirmation e-mails: order number and date, items,
    prices, shipping / payment, delivery address and contact, right of withdrawal and the link to
    the terms and conditions (Directive 2011/83/EU, Art. 8(7)), below them the model withdrawal form and
    the whole accepted terms (partials/contract); for a bank transfer the payment
    details (partials/payment-details). All texts come from
    ShopOrderEmailTemplate in the language of the order ($tpl), amounts are formatted ($items,
    $amounts); everything is escaped ({{ }}), the buyer's note keeps its line breaks.
    Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')
@php
    $l = $tpl['labels'];
    $th = 'padding:10px 12px;background:#fafafa;font-size:12px;font-weight:600;color:#52525b;border-bottom:1px solid #ececea;';
    $td = 'padding:10px 12px;font-size:13px;color:#18181b;border-bottom:1px solid #ececea;';
    $label = 'padding:10px 16px;background:#fafafa;font-size:13px;font-weight:600;color:#52525b;width:38%;border-bottom:1px solid #ececea;';
    $value = 'padding:10px 16px;font-size:13px;color:#18181b;border-bottom:1px solid #ececea;';
@endphp

@section('lang', $tpl['htmlLang'])
@section('title', $heading)
@section('width', '600')
@section('padding', '32px')

@section('content')
<h1 style="margin:0 0 20px;font-size:19px;font-weight:700;color:#18181b;">{{ $heading }}</h1>

<p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#3f3f46;">
{{ $l['greeting'] }}{{ $contact['full_name'] !== '' ? ', ' . $contact['full_name'] : '' }},
</p>
<p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#3f3f46;white-space:pre-line;">{{ $intro }}</p>

<p style="margin:0 0 10px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#71717a;">{{ $l['summary_header'] }}</p>

{{-- Order number + date --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:16px;">
<tr>
<td style="{{ $label }}">{{ $l['label_order_number'] }}</td>
<td style="{{ $value }}font-weight:700;">{{ $order->order_number }}</td>
</tr>
<tr>
<td style="{{ $label }}border-bottom:0;">{{ $l['label_date'] }}</td>
<td style="{{ $value }}border-bottom:0;">{{ \App\Support\Time\AppTime::display($order->created_at, 'd.m.Y H:i T') }}</td>
</tr>
</table>

{{-- Items --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:16px;">
<tr>
<td style="{{ $th }}">{{ $l['label_product'] }}</td>
<td style="{{ $th }}text-align:center;">{{ $l['label_quantity'] }}</td>
<td style="{{ $th }}text-align:right;">{{ $l['label_unit_price'] }}</td>
<td style="{{ $th }}text-align:right;">{{ $l['label_line_total'] }}</td>
</tr>
@foreach ($items as $item)
<tr>
<td style="{{ $td }}">{{ $item['name'] }}</td>
<td style="{{ $td }}text-align:center;white-space:nowrap;">{{ $item['quantity'] }}</td>
<td style="{{ $td }}text-align:right;white-space:nowrap;">{{ $item['unit'] }}</td>
<td style="{{ $td }}text-align:right;white-space:nowrap;">{{ $item['total'] }}</td>
</tr>
@endforeach
</table>

{{-- Prices --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:16px;">
<tr>
<td style="{{ $label }}">{{ $l['label_subtotal'] }}</td>
<td style="{{ $value }}text-align:right;">{{ $amounts['subtotal'] }}</td>
</tr>
@if ($amounts['discount'])
<tr>
<td style="{{ $label }}">{{ $l['label_discount'] }}{{ $order->coupon ? ' (' . $order->coupon->code . ')' : '' }}</td>
<td style="{{ $value }}text-align:right;">{{ $amounts['discount'] }}</td>
</tr>
@endif
<tr>
<td style="{{ $label }}">{{ $l['label_shipping'] }}{{ $order->shippingMethod ? ' – ' . $order->shippingMethod->textIn('name', $order->lang) : '' }}</td>
<td style="{{ $value }}text-align:right;">{{ $amounts['shipping'] }}</td>
</tr>
@if (($deliveryDays = $order->shippingMethod?->deliveryDays()) !== null)
<tr>
<td style="{{ $label }}">{{ $l['label_delivery_days'] }}</td>
<td style="{{ $value }}text-align:right;">{{ $deliveryDays }}</td>
</tr>
@endif
@if ($order->paymentMethod)
<tr>
<td style="{{ $label }}">{{ $l['label_payment'] }}</td>
<td style="{{ $value }}text-align:right;">{{ $order->paymentMethod->textIn('name', $order->lang) }}</td>
</tr>
@endif
@if ($amounts['fee'])
<tr>
<td style="{{ $label }}">{{ $l['label_payment_fee'] }}</td>
<td style="{{ $value }}text-align:right;">{{ $amounts['fee'] }}</td>
</tr>
@endif
@if ($amounts['rounding'])
<tr>
<td style="{{ $label }}">{{ $l['label_rounding'] }}</td>
<td style="{{ $value }}text-align:right;">{{ $amounts['rounding'] }}</td>
</tr>
@endif
<tr>
<td style="{{ $label }}color:#18181b;">{{ $l['label_total'] }}</td>
<td style="{{ $value }}text-align:right;font-size:15px;font-weight:700;">{{ $amounts['total'] }}</td>
</tr>
@if ($amounts['due'])
<tr>
<td style="{{ $label }}color:#18181b;">{{ $l['label_amount_due'] }}</td>
<td style="{{ $value }}text-align:right;font-weight:700;">{{ $amounts['due'] }}</td>
</tr>
@endif
@foreach ($amounts['vat'] as $rate => $vat)
<tr>
<td style="{{ $label }}font-weight:400;{{ $loop->last ? 'border-bottom:0;' : '' }}">{{ $l['label_vat'] }} {{ $rate }}</td>
<td style="{{ $value }}text-align:right;color:#52525b;{{ $loop->last ? 'border-bottom:0;' : '' }}">{{ $vat }}</td>
</tr>
@endforeach
</table>

{{-- Delivery address + contact --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:24px;">
@foreach (array_filter($order->addresses()) ?: ['delivery' => null] as $kind => $address)
<tr>
<td style="{{ $label }}">{{ $l['label_' . $kind] }}</td>
<td style="{{ $value }}">
{{ $contact['full_name'] }}@if ($contact['company'])<br>{{ $contact['company'] }}@endif
@if ($address)<br>{{ $address['address'] }}
<br>{{ trim($address['postal_code'] . ' ' . $address['city']) }}
<br>{{ \App\Apps\Shop\Support\DeliveryCountries::name($address['country'], $order->lang ?: 'cz') }}@endif
</td>
</tr>
@endforeach
@if ($order->pickup_point)
<tr>
<td style="{{ $label }}">{{ $l['label_pickup_point'] }}</td>
<td style="{{ $value }}">{{ $order->pickup_point }}</td>
</tr>
@endif
@php($lastContactRow = !$order->customer_note && !$contact['ico'] && !$contact['dic'])
<tr>
<td style="{{ $label }}{{ $lastContactRow ? 'border-bottom:0;' : '' }}">{{ $l['label_contact'] }}</td>
<td style="{{ $value }}{{ $lastContactRow ? 'border-bottom:0;' : '' }}">
{{ $contact['email'] }}@if ($contact['phone'])<br>{{ $contact['phone'] }}@endif
</td>
</tr>
@if ($contact['ico'] || $contact['dic'])
<tr>
<td style="{{ $label }}{{ $order->customer_note ? '' : 'border-bottom:0;' }}">{{ $l['label_company_ids'] }}</td>
<td style="{{ $value }}{{ $order->customer_note ? '' : 'border-bottom:0;' }}">{{ $contact['ico'] ?: '–' }} / {{ $contact['dic'] ?: '–' }}</td>
</tr>
@endif
@if ($order->customer_note)
<tr>
<td style="{{ $label }}border-bottom:0;">{{ $l['label_notes'] }}</td>
<td style="{{ $value }}border-bottom:0;white-space:pre-line;">{{ $order->customer_note }}</td>
</tr>
@endif
</table>

{{-- Where to pay a bank transfer (audit B-04) --}}
@include('shop::emails.partials.payment-details', ['total' => $amounts['total']])
@include('shop::emails.partials.order-button')

{{-- Right of withdrawal with the link to the online form (§ 1830a of the Czech Civil Code) + terms and conditions --}}
@if ($isConsumer)
<p style="margin:0 0 12px;font-size:13px;line-height:1.6;color:#52525b;">{{ $l['withdrawal_info'] }}</p>
<p style="margin:0 0 12px;font-size:13px;line-height:1.6;">
<a href="{{ $withdrawalUrl }}" style="color:#2563eb;text-decoration:underline;">{{ $l['withdrawal_link'] }}</a>
</p>
@endif
<p style="margin:0 0 20px;font-size:13px;line-height:1.6;">
<a href="{{ $tosUrl }}" style="color:#2563eb;text-decoration:underline;">{{ $l['terms_link'] }}</a>
</p>

<p style="margin:0;font-size:13px;line-height:1.6;color:#71717a;white-space:pre-line;">{{ $tpl['outro'] }}</p>

@include('shop::emails.partials.contract')
@endsection
