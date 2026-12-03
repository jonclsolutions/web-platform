{{--
    @file security-alert.blade.php
    @path resources/views/emails/core/security-alert.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Alert of a critical security event (SecurityAlertMail): what, when, from which IP
    and on which page, a button to the event in the monitoring and how to stop these e-mails.
    $kind 'probing' (issue #84): one IP keeps trying to inject attack code - its own heading and
    window (per IP).
    Shell, brand header and company footer: emails/layouts/auth.blade.php (the admin e-mails).
--}}
@extends('emails.layouts.auth')
@php
    /** Brand name and colour (also used by the layout) - the colour can come from the Mailable (accentColor). */
    $brand  = $companyName ?? config('app.name');
    $accent = $accentColor ?? '#18181b';
    $time   = \App\Support\Time\AppTime::display($event->last_seen_at, 'd.m.Y H:i T'); // the zone of the installation (issue #86)
@endphp

@section('title', 'Security alert')

{{-- Preheader: preview text shown in the inbox list, hidden in the body --}}
@section('preheader')
    {{ $typeLabel }} from {{ $event->ip_address ?? 'an unknown IP address' }} at {{ $time }}.
@endsection

@section('content')
{{-- Security notice --}}
<tr>
<td style="padding:24px 40px 0;">
    <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:4px;padding:14px 16px;">
        <p style="margin:0;font-size:15px;line-height:1.6;color:#b91c1c;">
            @if (($kind ?? 'critical') === 'probing')
                <strong>Repeated attack attempt: {{ $typeLabel }}</strong>
            @else
                <strong>Critical security event: {{ $typeLabel }}</strong>
            @endif
        </p>
    </div>
</td>
</tr>

{{-- Body copy --}}
<tr>
<td style="padding:20px 40px 0;">
    <p style="margin:0 0 12px;font-size:16px;line-height:1.5;color:#484848;">
        Time: <strong style="color:#222222;">{{ $time }}</strong><br>
        IP address: <strong style="color:#222222;">{{ $event->ip_address ?? 'unknown' }}</strong><br>
        Page: <strong style="color:#222222;">{{ $event->route ?? 'unknown' }}</strong><br>
        Occurrences so far: <strong style="color:#222222;">{{ $event->occurrences }}</strong>
    </p>
    <p style="margin:0 0 24px;font-size:16px;line-height:1.5;color:#484848;">
        Open the event in the security monitoring - it explains what happened and what to do.
        @if (($kind ?? 'critical') === 'probing')
            Further attempts from this IP address within {{ $windowMinutes }} minutes are not e-mailed;
            the monitoring shows them all, with every tried address.
        @else
            Further critical events of this type within {{ $windowMinutes }} minutes are not e-mailed;
            the monitoring shows them all.
        @endif
    </p>
</td>
</tr>

{{-- CTA button --}}
<tr>
<td style="padding:0 40px 28px;">
    <table role="presentation" cellpadding="0" cellspacing="0">
    <tr>
    <td style="background:{{ $accent }};border-radius:4px;">
        <a href="{{ $eventUrl }}"
           style="display:inline-block;padding:14px 24px;font-size:16px;font-weight:600;
                  color:#ffffff;text-decoration:none;border-radius:4px;">
            Open the event
        </a>
    </td>
    </tr>
    </table>
</td>
</tr>

{{-- How to stop --}}
<tr>
<td style="padding:0 40px 32px;">
    <p style="margin:0;font-size:13px;line-height:1.5;color:#71717a;">
        You get these e-mails because you switched them on in My account → Preferences. You can
        switch them off there at any time.
    </p>
    <p style="margin:12px 0 0;font-size:16px;line-height:1.5;color:#484848;">
        Thanks,<br>
        The {{ $brand }} team
    </p>
</td>
</tr>
@endsection
