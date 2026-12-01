{{--
    @file alert.blade.php
    @path app/Apps/JsServers/Resources/views/emails/alert.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description E-mail of JS Servery (ServerAlertMail): servers got a problem (red notice; per
    server its name, domain and the lines of its new problems) or their problems are gone (green
    notice; per server what works again, or why it is not watched any more); a button to the
    server / to JS Servery and how to stop these e-mails. Shell, brand header and company footer:
    emails/layouts/auth.blade.php.
    @note Only names of servers and checks and sentences of their results - no secrets or personal data.
--}}
@extends('emails.layouts.auth')
@php
    /** Brand name and colour (also used by the layout). */
    $brand  = $companyName ?? config('app.name');
    $accent = $accentColor ?? '#18181b';
@endphp

@section('title', $isProblem ? 'JS Servery: problem' : 'JS Servery: resolved')

{{-- Preheader: preview text shown in the inbox list, hidden in the body --}}
@section('preheader')
    {{ $isProblem ? 'A problem' : 'Resolved' }}: {{ collect($servers)->pluck('name')->implode(', ') }} ({{ $time }}).
@endsection

@section('content')
{{-- Notice --}}
<tr>
<td style="padding:24px 40px 0;">
    @if ($isProblem)
    <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:4px;padding:14px 16px;">
        <p style="margin:0;font-size:15px;line-height:1.6;color:#b91c1c;">
            <strong>{{ count($servers) === 1 ? 'A server of a client has a problem.' : count($servers) . ' servers of clients have a problem.' }}</strong>
        </p>
    </div>
    @else
    <div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:4px;padding:14px 16px;">
        <p style="margin:0;font-size:15px;line-height:1.6;color:#047857;">
            <strong>{{ count($servers) === 1 ? 'The problem of a server is gone.' : 'The problems of ' . count($servers) . ' servers are gone.' }}</strong>
        </p>
    </div>
    @endif
</td>
</tr>

{{-- The servers --}}
<tr>
<td style="padding:20px 40px 0;">
    <p style="margin:0 0 8px;font-size:16px;line-height:1.5;color:#484848;">
        Time: <strong style="color:#222222;">{{ $time }}</strong>
    </p>
    @foreach ($servers as $server)
    <p style="margin:16px 0 4px;font-size:16px;line-height:1.5;color:#222222;font-weight:600;">
        {{ $server['name'] }} <span style="font-weight:400;color:#71717a;">({{ $server['domain'] }})</span>
    </p>
    @if ($server['note'])
    <p style="margin:0 0 6px;font-size:15px;line-height:1.6;color:#484848;">{{ $server['note'] }}</p>
    @endif
    <ul style="margin:0 0 12px;padding-left:20px;font-size:15px;line-height:1.6;color:#484848;">
        @foreach ($server['items'] as $item)
            <li><strong style="color:#222222;">{{ $item['label'] }}</strong>@if ($item['text'] !== '') - {{ $item['text'] }}@endif</li>
        @endforeach
    </ul>
    @endforeach
    <p style="margin:12px 0 24px;font-size:16px;line-height:1.5;color:#484848;">
        {{ $isProblem
            ? 'You get one e-mail per problem and one when it is gone. Connect to the server over SSH - the page of the server shows the command.'
            : 'The page shows every server and its history.' }}
    </p>
</td>
</tr>

{{-- CTA button --}}
<tr>
<td style="padding:0 40px 28px;">
    <table role="presentation" cellpadding="0" cellspacing="0">
    <tr>
    <td style="background:{{ $accent }};border-radius:4px;">
        <a href="{{ $buttonUrl }}"
           style="display:inline-block;padding:14px 24px;font-size:16px;font-weight:600;
                  color:#ffffff;text-decoration:none;border-radius:4px;">
            {{ $buttonText }}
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
        You get these e-mails because you switched them on in JS Servery → Nastavení. You can switch
        them off there at any time.
    </p>
    <p style="margin:12px 0 0;font-size:16px;line-height:1.5;color:#484848;">
        Thanks,<br>
        The {{ $brand }} team
    </p>
</td>
</tr>
@endsection
