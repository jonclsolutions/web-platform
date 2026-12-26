{{--
    @file complaint.blade.php
    @path app/Apps/Shop/Resources/views/emails/complaint.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Confirmation of the receipt / of the settlement of a complaint (ShopComplaintMail), same look as the other e-mails
    of an order. All texts come from ShopOrderEmailTemplate ($tpl); everything written by people is escaped.
    Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')
@php
    $label = 'padding:10px 16px;background:#fafafa;font-size:13px;font-weight:600;color:#52525b;width:38%;';
    $value = 'padding:10px 16px;font-size:13px;color:#18181b;white-space:pre-line;';
    $line = 'border-bottom:1px solid #ececea;';
@endphp

@section('lang', $tpl['htmlLang'])
@section('title', $heading)
@section('width', '600')
@section('padding', '32px')

@section('content')
<h1 style="margin:0 0 20px;font-size:19px;font-weight:700;color:#18181b;">{{ $heading }}</h1>

<p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#3f3f46;">{{ $tpl['labels']['greeting'] }},</p>
<p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#3f3f46;white-space:pre-line;">{{ $intro }}</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:24px;">
@foreach ($rows as $name => $text)
<tr>
<td style="{{ $label }}{{ $loop->last ? '' : $line }}">{{ $name }}</td>
<td style="{{ $value }}{{ $loop->last ? '' : $line }}">{{ $text }}</td>
</tr>
@endforeach
</table>

<p style="margin:0;font-size:13px;line-height:1.6;color:#71717a;white-space:pre-line;">{{ $tpl['outro'] }}</p>
@endsection
