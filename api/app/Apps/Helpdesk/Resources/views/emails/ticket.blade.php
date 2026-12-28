{{--
    @file ticket.blade.php
    @path app/Apps/Helpdesk/Resources/views/emails/ticket.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description E-mail of a report to its reporter (HelpdeskTicketMail): what happened, the text of
    the answer, the button to the report. Shell: emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')

@section('title', $heading)
@section('brand', $heading)

@section('content')
<p style="margin:0 0 18px;font-size:15px;line-height:1.55;color:#18181b;">{{ $intro }}</p>
@if ($reply !== '')
<p style="margin:0 0 22px;padding:14px 16px;border:1px solid #ececea;border-radius:10px;font-size:14px;line-height:1.55;color:#18181b;white-space:pre-line;">{{ $reply }}</p>
@endif
<a href="{{ $url }}" style="display:inline-block;padding:11px 22px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:999px;font-size:14px;font-weight:600;">
{{ $button }}
</a>
<p style="margin:20px 0 0;font-size:12px;line-height:1.5;color:#71717a;">{{ $note }}</p>
@endsection
