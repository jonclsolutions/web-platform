{{--
    @file team.blade.php
    @path app/Apps/Helpdesk/Resources/views/emails/team.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description Internal e-mail (HelpdeskTeamMail) to an account that switched it on: the summary of
    the report and the button to the administration. Shell: emails/layouts/card.blade.php.
--}}
@extends('emails.layouts.card')

@section('title', $heading)
@section('brand', $heading)

@section('content')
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
You get this e-mail because you switched on the e-mails of the reports (Helpdesk, page Reports, the envelope button). The same button switches them off.
</p>
@endsection
