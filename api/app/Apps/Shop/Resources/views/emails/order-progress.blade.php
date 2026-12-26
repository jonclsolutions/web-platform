{{--
    @file order-progress.blade.php
    @path app/Apps/Shop/Resources/views/emails/order-progress.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description E-mail about a step of an order (ShopOrderProgress), same look as the order confirmation: intro of the
    kind, the rows that belong to it and the link to the tracking of the parcel. All texts come from
    ShopOrderEmailTemplate in the language of the order ($tpl); everything is escaped.
    Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')
@php
    $l = $tpl['labels'];
    $title = $l[$kind . '_subject'];
    $label = 'padding:10px 16px;background:#fafafa;font-size:13px;font-weight:600;color:#52525b;width:38%;';
    $value = 'padding:10px 16px;font-size:13px;color:#18181b;';
    $line = 'border-bottom:1px solid #ececea;';
@endphp

@section('lang', $tpl['htmlLang'])
@section('title', $title)
@section('width', '600')
@section('padding', '32px')

@section('content')
<h1 style="margin:0 0 20px;font-size:19px;font-weight:700;color:#18181b;">{{ $title }}</h1>

<p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#3f3f46;">
{{ $l['greeting'] }}{{ $contact['full_name'] !== '' ? ', ' . $contact['full_name'] : '' }},
</p>
<p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#3f3f46;white-space:pre-line;">{{ $l[$kind . '_intro'] }}</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:24px;">
@foreach ($rows as $name => $text)
<tr>
<td style="{{ $label }}{{ $loop->last ? '' : $line }}">{{ $name }}</td>
<td style="{{ $value }}{{ $loop->last ? '' : $line }}white-space:pre-line;">{{ $text }}</td>
</tr>
@endforeach
</table>

@if ($trackingUrl)
<p style="margin:0 0 16px;font-size:13px;"><a href="{{ $trackingUrl }}" style="color:#2563eb;text-decoration:underline;">{{ $l['tracking_link'] }}</a></p>
@endif
@include('shop::emails.partials.order-button')

<p style="margin:0;font-size:13px;line-height:1.6;color:#71717a;white-space:pre-line;">{{ $tpl['outro'] }}</p>
@endsection
