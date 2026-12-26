{{--
    @file new-order.blade.php
    @path app/Apps/Shop/Resources/views/emails/new-order.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description E-mail to the shop about a new order or one canceled by the buyer or for not being paid (ShopNewOrder): number, amount, payment with its state and shipping, link to the order in the
        administration. No personal data of the buyer. Czech and English - the language of a shared mailbox is not known.
    Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')
@php
    $label = 'padding:10px 16px;background:#fafafa;font-size:13px;font-weight:600;color:#52525b;width:38%;border-bottom:1px solid #ececea;';
    $value = 'padding:10px 16px;font-size:13px;color:#18181b;border-bottom:1px solid #ececea;';
    $rows = array_filter([
        'Objednávka / Order' => $order->order_number,
        'Celkem / Total'     => $total,
        'Položky / Items'    => (int) $order->items->sum('quantity'),
        'Platba / Payment'   => $order->paymentMethod?->name,
        'Stav platby / Payment state' => $paymentState,
        'Doprava / Shipping' => $order->shippingMethod?->name,
    ]);
@endphp

@section('lang', 'cs')
@section('title', $heading)
@section('width', '600')
@section('padding', '32px')

@section('content')
<h1 style="margin:0 0 20px;font-size:19px;font-weight:700;color:#18181b;">{{ $heading }}</h1>
@if ($canceled && $order->payment_status === 'paid' && (float) $order->final_amount > 0)
<p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#18181b;">Objednávka byla zaplacená. Vraťte peníze v jejím detailu. / The order was paid. Return the money in its detail.</p>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:24px;">
@foreach ($rows as $name => $text)
<tr><td style="{{ $label }}">{{ $name }}</td><td style="{{ $value }}">{{ $text }}</td></tr>
@endforeach
</table>
<p style="margin:0 0 24px;"><a href="{{ $url }}" style="display:inline-block;padding:10px 20px;border-radius:999px;background:#18181b;color:#ffffff;font-size:13px;font-weight:600;text-decoration:none;">Otevřít objednávku / Open the order</a></p>
<p style="margin:0;font-size:13px;line-height:1.6;color:#71717a;">E-mail vypnete v E-shop → Nastavení prodeje. / Switch this e-mail off in E-shop → Sale settings.</p>
@endsection
