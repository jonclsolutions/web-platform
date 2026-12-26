{{--
    @file low-stock.blade.php
    @path app/Apps/Shop/Resources/views/emails/low-stock.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description E-mail to the shop about goods that are running out (ShopLowStock): names, pieces, link to the list. Czech and English.
    Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')

@section('lang', 'cs')
@section('title', 'Dochází zboží / Goods running out')
@section('width', '600')
@section('padding', '32px')

@section('content')
<h1 style="margin:0 0 20px;font-size:19px;font-weight:700;color:#18181b;">Dochází zboží / Goods running out</h1>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:16px;">
@foreach ($rows as $row)
<tr><td style="padding:10px 16px;font-size:13px;color:#18181b;border-bottom:1px solid #ececea;">{{ $row['name'] }}</td><td style="padding:10px 16px;font-size:13px;font-weight:600;color:#18181b;text-align:right;white-space:nowrap;border-bottom:1px solid #ececea;">{{ $row['pieces'] }} ks / pcs</td></tr>
@endforeach
</table>
@if ($count > count($rows))
<p style="margin:0 0 16px;font-size:14px;line-height:1.6;color:#18181b;">A dalších {{ $count - count($rows) }}. / And {{ $count - count($rows) }} more.</p>
@endif
<p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#18181b;">Celkem je na úrovni upozornění {{ $all }} položek. / {{ $all }} items are at their warning level.</p>
<p style="margin:0 0 24px;"><a href="{{ $url }}" style="display:inline-block;padding:10px 20px;border-radius:999px;background:#18181b;color:#ffffff;font-size:13px;font-weight:600;text-decoration:none;">Otevřít seznam / Open the list</a></p>
<p style="margin:0;font-size:13px;line-height:1.6;color:#71717a;">E-mail vypnete v E-shop → Nastavení prodeje. / Switch this e-mail off in E-shop → Sale settings.</p>
@endsection
