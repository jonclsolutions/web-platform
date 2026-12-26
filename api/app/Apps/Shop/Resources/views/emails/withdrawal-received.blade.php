{{--
    @file withdrawal-received.blade.php
    @path app/Apps/Shop/Resources/views/emails/withdrawal-received.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Confirmation of a withdrawal from the contract (ShopWithdrawalReceived), same look as
    the other e-mails of an order: the receipt, a copy of the withdrawal and its date and time. All
    texts come from ShopOrderEmailTemplate ($tpl); everything the visitor wrote is escaped.
    Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')
@php
    $l = $tpl['labels'];
    $label = 'padding:10px 16px;background:#fafafa;font-size:13px;font-weight:600;color:#52525b;width:38%;border-bottom:1px solid #ececea;';
    $value = 'padding:10px 16px;font-size:13px;color:#18181b;border-bottom:1px solid #ececea;';
@endphp

@section('lang', $tpl['htmlLang'])
@section('title', $l['withdrawal_subject'])
@section('width', '600')
@section('padding', '32px')

@section('content')
<h1 style="margin:0 0 20px;font-size:19px;font-weight:700;color:#18181b;">{{ $l['withdrawal_subject'] }}</h1>

<p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#3f3f46;">{{ $l['greeting'] }},</p>
<p style="margin:0 0 24px;font-size:14px;line-height:1.6;color:#3f3f46;white-space:pre-line;">{{ $l['withdrawal_intro'] }}</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ececea;border-radius:10px;overflow:hidden;margin-bottom:24px;">
<tr>
<td colspan="2" style="{{ $value }}">{{ $l['withdrawal_statement'] }}</td>
</tr>
<tr>
<td style="{{ $label }}">{{ $l['label_order_number'] }}</td>
<td style="{{ $value }}font-weight:700;">{{ $withdrawal->order_number }}</td>
</tr>
<tr>
<td style="{{ $label }}">{{ $l['label_withdrawal_scope'] }}</td>
<td style="{{ $value }}white-space:pre-line;">{{ $withdrawal->scope ?: $l['withdrawal_scope_all'] }}</td>
</tr>
<tr>
<td style="{{ $label }}">{{ $l['label_withdrawal_name'] }}</td>
<td style="{{ $value }}">{{ $withdrawal->name }}</td>
</tr>
<tr>
<td style="{{ $label }}">{{ $l['label_contact'] }}</td>
<td style="{{ $value }}">{{ $withdrawal->email }}</td>
</tr>
<tr>
<td style="{{ $label }}border-bottom:0;">{{ $l['label_withdrawal_sent_at'] }}</td>
<td style="{{ $value }}border-bottom:0;font-weight:700;">{{ $sentAt }}</td>
</tr>
</table>

<p style="margin:0;font-size:13px;line-height:1.6;color:#71717a;white-space:pre-line;">{{ $tpl['outro'] }}</p>
@endsection
