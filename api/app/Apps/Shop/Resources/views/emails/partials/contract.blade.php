{{--
    @file contract.blade.php
    @path app/Apps/Shop/Resources/views/emails/partials/contract.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description End of the order confirmation: the model withdrawal form of the Czech Government Regulation No. 29/2023 Coll.
    (only for a consumer) and the whole wording of the terms the buyer accepted. Written out in the e-mail and not only linked - the
    buyer keeps it even when the web changes. Expects $l (labels), $terms (DocumentVersion or null), $isConsumer, $seller (SiteSetting).
--}}
@php
    $h = 'margin:28px 0 8px;padding-top:20px;border-top:1px solid #ececea;font-size:15px;font-weight:700;color:#18181b;';
    $p = 'margin:0 0 10px;font-size:12px;line-height:1.6;color:#52525b;';
@endphp
@if ($isConsumer)
<h2 style="{{ $h }}">{{ $l['form_heading'] }}</h2>
<p style="{{ $p }}">{{ $l['form_note'] }}</p>
<p style="{{ $p }}">{{ $l['form_addressee'] }}: {{ collect([$seller?->company_name, $seller?->address, $seller?->contact_email])->filter()->implode(', ') }}</p>
@foreach (['form_statement', 'form_dates', 'form_name', 'form_address', 'form_date', 'form_signature'] as $row)
<p style="{{ $p }}">{{ $l[$row] }}: ____________________</p>
@endforeach
<p style="{{ $p }}">{{ $l['form_footnote'] }}</p>
@endif
@if ($terms)
<h2 style="{{ $h }}">{{ $l['terms_full_heading'] }}</h2>
<p style="{{ $p }}">{{ $l['terms_effective'] }} {{ $terms->effective_from->format('d.m.Y') }}</p>
@foreach ($terms->sections as $section)
@if (!empty($section['heading']))
<h3 style="margin:16px 0 4px;font-size:13px;font-weight:700;color:#18181b;">{{ $terms->auto_numbering ? $loop->iteration . '. ' : '' }}{{ $section['heading'] }}</h3>
@endif
<p style="{{ $p }}white-space:pre-line;">{{ $section['content'] }}</p>
@endforeach
@endif
