{{--
    @file cart-reminder.blade.php
    @path app/Apps/Shop/Resources/views/emails/cart-reminder.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Reminder of an unfinished purchase (ShopCartReminderMail): the goods, the link back to the cart and the link that deletes the address.
    Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')

@section('lang', $htmlLang)
@section('title', $texts['heading'])
@section('width', '600')
@section('padding', '32px')

@section('content')
<h1 style="margin:0 0 16px;font-size:19px;font-weight:700;color:#18181b;">{{ $texts['heading'] }}</h1>
<p style="margin:0 0 16px;font-size:14px;line-height:1.6;color:#18181b;">{{ $texts['intro'] }}</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:20px;">
@foreach ($goods as $row)
<tr><td style="padding:10px 16px;font-size:13px;color:#18181b;border-bottom:1px solid #ececea;">{{ $row['name'] }}</td><td style="padding:10px 16px;font-size:13px;color:#18181b;text-align:right;white-space:nowrap;border-bottom:1px solid #ececea;">{{ $row['quantity'] }} {{ $texts['pieces'] }}</td></tr>
@endforeach
</table>
<p style="margin:0 0 20px;"><a href="{{ $url }}" style="display:inline-block;padding:10px 20px;border-radius:999px;background:#18181b;color:#ffffff;font-size:13px;font-weight:600;text-decoration:none;">{{ $texts['button'] }}</a></p>
<p style="margin:0 0 20px;font-size:13px;line-height:1.6;color:#52525b;">{{ $texts['note'] }}</p>
<p style="margin:0;font-size:12px;line-height:1.6;color:#71717a;">{{ $texts['why'] }} <a href="{{ $forgetUrl }}" style="color:#52525b;">{{ $texts['forget'] }}</a>.</p>
@endsection
