{{--
    @file reservation.blade.php
    @path app/Apps/Booking/Resources/views/emails/reservation.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description E-mail of a reservation to the visitor (BookingConfirmationMail,
    BookingCancelledMail) in the language of the reservation: the heading, the greeting with the
    name, the intro, the heading of the summary and the summary (event, day and time, place,
    persons), the text of the event for the confirmation, the reason of a cancellation, the cancel
    button with its deadline, and the closing line. Same look as the other transactional e-mails
    (emails/layouts/card.blade.php), shared footer with the company contacts.
--}}
@extends('emails.layouts.card')

@section('title', $heading)
@section('brand', $heading)

@section('content')
<p style="margin:0 0 6px;font-size:15px;line-height:1.55;color:#18181b;">{{ $greeting }}{{ $name !== '' ? ', ' . $name : '' }},</p>
<p style="margin:0 0 16px;font-size:15px;line-height:1.55;color:#18181b;">{{ $intro }}</p>
<p style="margin:0 0 8px;font-size:13px;font-weight:600;color:#52525b;">{{ $summaryHeader }}</p>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:0 0 18px;border:1px solid #ececea;border-radius:10px;border-collapse:separate;">
@foreach ($summary as $row)
<tr>
<td style="padding:9px 14px;font-size:13px;color:#71717a;white-space:nowrap;vertical-align:top;">{{ $row['label'] }}</td>
<td style="padding:9px 14px;font-size:14px;font-weight:600;color:#18181b;">{{ $row['value'] }}</td>
</tr>
@endforeach
</table>
@if ($eventNote !== '')
<p style="margin:0 0 16px;font-size:14px;line-height:1.55;color:#3f3f46;white-space:pre-line;">{{ $eventNote }}</p>
@endif
@if ($reason !== '')
<p style="margin:0 0 16px;font-size:14px;line-height:1.55;color:#3f3f46;white-space:pre-line;">{{ $reason }}</p>
@endif
@if ($cancelUrl)
<a href="{{ $cancelUrl }}" style="display:inline-block;padding:10px 20px;background:#ffffff;color:#18181b;text-decoration:none;border:1px solid #d4d4d8;border-radius:999px;font-size:13px;font-weight:600;">{{ $cancelText }}</a>
<p style="margin:10px 0 0;font-size:12px;line-height:1.5;color:#71717a;">{{ $cancelNote }}</p>
@endif
@if ($outro !== '')
<p style="margin:18px 0 0;font-size:12px;line-height:1.5;color:#71717a;">{{ $outro }}</p>
@endif
@endsection
