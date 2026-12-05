{{--
    @file new-reservation.blade.php
    @path app/Apps/Booking/Resources/views/emails/new-reservation.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Internal e-mail (BookingNewReservationMail) to an administrator who switched it on:
    a new reservation of the public pages - the summary (event, time, name, persons), the button to
    the reservation in the administration and how to switch these e-mails off. Never the contact
    or the note of the visitor. Shell (header bar, card, company footer): emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')

@section('title', 'New reservation')
@section('brand', 'New reservation')

@section('content')
<p style="margin:0 0 14px;font-size:15px;line-height:1.55;color:#18181b;">A visitor made a reservation on the public pages:</p>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:0 0 22px;border:1px solid #ececea;border-radius:10px;border-collapse:separate;">
@foreach ($rows as $row)
<tr>
<td style="padding:9px 14px;font-size:13px;color:#71717a;white-space:nowrap;vertical-align:top;">{{ $row['label'] }}</td>
<td style="padding:9px 14px;font-size:14px;font-weight:600;color:#18181b;">{{ $row['value'] }}</td>
</tr>
@endforeach
</table>
<a href="{{ $adminUrl }}" style="display:inline-block;padding:11px 22px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:999px;font-size:14px;font-weight:600;">
Open in the administration
</a>
<p style="margin:20px 0 0;font-size:12px;line-height:1.5;color:#71717a;">
You get this e-mail because you switched on the e-mails of new reservations (JS Rezervace, page Reservations, the envelope button). The same button switches them off.
</p>
@endsection
