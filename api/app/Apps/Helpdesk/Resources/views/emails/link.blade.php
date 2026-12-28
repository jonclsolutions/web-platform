{{--
    @file link.blade.php
    @path app/Apps/Helpdesk/Resources/views/emails/link.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description E-mail with the one-time link to the Helpdesk (HelpdeskLinkMail): what it opens, the
    button, how long it is valid. Shell: emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')

@section('title', $heading)
@section('brand', $heading)

@section('content')
<p style="margin:0 0 22px;font-size:15px;line-height:1.55;color:#18181b;">{{ $intro }}</p>
<a href="{{ $url }}" style="display:inline-block;padding:11px 22px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:999px;font-size:14px;font-weight:600;">
{{ $button }}
</a>
<p style="margin:20px 0 0;font-size:12px;line-height:1.5;color:#71717a;">{{ $note }}</p>
@endsection
