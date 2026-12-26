{{--
    @file cart-reminder-confirm.blade.php
    @path app/Apps/Shop/Resources/views/emails/cart-reminder-confirm.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Confirmation of the wish of a purchase reminder (ShopCartReminderConfirmMail).
    Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')

@section('lang', $htmlLang)
@section('title', $texts['heading'])
@section('width', '600')
@section('padding', '32px')

@section('content')
<h1 style="margin:0 0 16px;font-size:19px;font-weight:700;color:#18181b;">{{ $texts['heading'] }}</h1>
<p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#18181b;">{{ $texts['intro'] }}</p>
<p style="margin:0 0 20px;"><a href="{{ $url }}" style="display:inline-block;padding:10px 20px;border-radius:999px;background:#18181b;color:#ffffff;font-size:13px;font-weight:600;text-decoration:none;">{{ $texts['button'] }}</a></p>
<p style="margin:0;font-size:13px;line-height:1.6;color:#52525b;">{{ $texts['ignore'] }}</p>
@endsection
