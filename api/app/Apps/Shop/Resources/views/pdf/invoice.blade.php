{{--
    @file invoice.blade.php
    @path app/Apps/Shop/Resources/views/pdf/invoice.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description A document of an order for the PDF (InvoicePdf): invoice, document about a received payment, correction. $d is the stored copy of the data
    (InvoiceContent), $l the words (InvoiceTexts). Everything is escaped.
--}}
@php
    $vat = !$d['without_vat'];
    $isInvoice = $invoice->kind === 'invoice';
    $isCredit = $invoice->kind === 'credit';
    $address = fn (?array $a) => array_filter([$a['address'] ?? null, trim(($a['postal_code'] ?? '') . ' ' . ($a['city'] ?? '')), ($a['country'] ?? 'CZ') === 'CZ' ? null : $a['country']]);
    // The VAT in CZK; VAT of another country is not declared here.
    $czk = $vat && !$d['oss_country'] ? ($d['czk'] ?? null) : null;
@endphp
<!DOCTYPE html>
<html lang="{{ $d['lang'] === 'cz' ? 'cs' : 'en' }}">
<head>
<meta charset="utf-8">
<title>{{ $title }} {{ $invoice->number }}</title>
<style>
    @page { margin: 36pt 36pt 48pt; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; line-height: 1.35; color: #18181b; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; text-align: left; font-weight: normal; padding: 0; }
    .muted { color: #5f5f67; }
    .small { font-size: 7.5pt; }
    .right { text-align: right; }
    .nowrap { white-space: nowrap; }
    h1 { font-size: 15pt; margin: 0; }
    .strong { font-weight: bold; }
    .box td { width: 50%; padding: 10pt 12pt 10pt 0; }
    .box { border-top: 0.75pt solid #d4d4d8; border-bottom: 0.75pt solid #d4d4d8; margin: 14pt 0 10pt; }
    .facts td { padding: 1.5pt 0; }
    .rows { margin-top: 14pt; }
    .rows th { font-size: 7.5pt; color: #5f5f67; border-bottom: 0.75pt solid #a1a1aa; padding: 3pt 4pt 3pt 0; }
    .rows td { border-bottom: 0.5pt solid #e4e4e7; padding: 4pt 4pt 4pt 0; }
    .rows th.right, .rows td.right { padding: 4pt 0 4pt 7pt; }
    tr { page-break-inside: avoid; }
    .sum { margin-top: 12pt; page-break-inside: avoid; }
    .total td { font-size: 12pt; font-weight: bold; border-top: 0.75pt solid #a1a1aa; padding-top: 5pt; }
    .sample { border: 1pt solid #b45309; color: #b45309; padding: 1pt 6pt; font-size: 9pt; }
</style>
</head>
<body>
<table>
    <tr>
        <td>
            <h1>{{ $title }}@if ($sample) <span class="sample">{{ $d['lang'] === 'cz' ? 'VZOR' : 'SAMPLE' }}</span>@endif</h1>
            <div style="font-size: 11pt;">{{ $invoice->number }}</div>
            <div class="muted">{{ $l['order'] }} {{ $d['order_number'] }}</div>
        </td>
        <td class="right" style="width: 160pt;">
            @if ($logo)<img src="{{ $logo }}" alt="" style="max-width: 150pt; max-height: 48pt;">@endif
        </td>
    </tr>
</table>

<table class="box">
    <tr>
        <td>
            <div class="muted small">{{ $l['seller'] }}</div>
            <div class="strong">{{ $d['seller']['name'] ?? '' }}</div>
            <div>{!! nl2br(e($d['seller']['address'] ?? '')) !!}</div>
            @if ($d['seller']['ico'] ?? null)<div>{{ $l['ico'] }}: {{ $d['seller']['ico'] }}</div>@endif
            @if ($d['seller']['dic'] ?? null)<div>{{ $l['dic'] }}: {{ $d['seller']['dic'] }}</div>@endif
            @if ($d['seller']['register'] ?? null)<div class="muted small">{{ $d['seller']['register'] }}</div>@endif
            <div class="muted small">{{ implode('  ', array_filter([$d['seller']['email'] ?? null, $d['seller']['phone'] ?? null])) }}</div>
            @if (!$vat)<div class="strong">{{ $l['no_vat'] }}</div>@endif
        </td>
        <td>
            <div class="muted small">{{ $l['buyer'] }}</div>
            <div class="strong">{{ $d['buyer']['name'] ?? '' }}</div>
            @if ($d['buyer']['person'] ?? null)<div>{{ $d['buyer']['person'] }}</div>@endif
            @foreach ($address($d['buyer']) as $line)<div>{{ $line }}</div>@endforeach
            @if ($d['buyer']['ico'] ?? null)<div>{{ $l['ico'] }}: {{ $d['buyer']['ico'] }}</div>@endif
            @if ($d['buyer']['dic'] ?? null)<div>{{ $l['dic'] }}: {{ $d['buyer']['dic'] }}</div>@endif
            @if ($d['delivery'] ?? null)<div class="muted small" style="margin-top: 5pt;">{{ $l['delivery'] }}: {{ implode(', ', $address($d['delivery'])) }}</div>@endif
        </td>
    </tr>
</table>

<table>
    <tr>
        <td style="width: 50%; padding-right: 12pt;">
            <table class="facts">
                <tr><td class="muted">{{ $l['issued_on'] }}</td><td class="nowrap">{{ $day($invoice->issued_on) }}</td></tr>
                @if ($vat || $isInvoice)<tr><td class="muted">{{ $l[$isCredit ? 'corrected_on' : ($isInvoice ? 'supplied_on' : 'received_on')] }}</td><td class="nowrap">{{ $day($invoice->supplied_on) }}</td></tr>@endif
                @if ($invoice->due_on)<tr><td class="muted">{{ $l['due_on'] }}</td><td class="nowrap">{{ $day($invoice->due_on) }}</td></tr>@endif
            </table>
        </td>
        <td>
            <table class="facts">
                @if ($d['payment'])<tr><td class="muted">{{ $l['payment'] }}</td><td>{{ $d['payment'] }}</td></tr>@endif
                @foreach ($d['bank'] as $key => $value)<tr><td class="muted">{{ $l[substr($key, 6)] ?? '' }}</td><td>{{ $value }}</td></tr>@endforeach
                @if ($isCredit)
                    <tr><td class="muted">{{ $l['original'] }}</td><td>{{ implode(', ', array_column($d['before'], 'number')) }}</td></tr>
                    <tr><td class="muted">{{ $l['reason'] }}</td><td>{{ $l['reason_' . $d['reason']] }}</td></tr>
                @endif
            </table>
        </td>
    </tr>
</table>

@if ($isInvoice)
<table class="rows">
    <thead>
        <tr>
            <th>{{ $l['item'] }}</th>
            <th class="right">{{ $l['quantity'] }}</th>
            <th class="right">{{ $l[$vat ? 'unit_net' : 'unit'] }}</th>
            @if ($vat)<th class="right">{{ $l['rate'] }}</th><th class="right">{{ $l['net'] }}</th>@endif
            <th class="right">{{ $l[$vat ? 'total' : 'total_no_vat'] }}</th>
        </tr>
    </thead>
    <tbody>
    @foreach ($d['rows'] as $row)
        <tr>
            <td>
                {{ \App\Apps\Shop\Support\InvoiceTexts::line($row, $l) }}
                @if ($row['regular'])<div class="muted small">{{ str_replace(['{price}', '{saved}'], [$money($row['regular']), $money(($row['regular'] - $row['unit']) * $row['quantity'])], $l['regular']) }}</div>@endif
            </td>
            <td class="right">{{ $row['type'] === 'goods' ? $row['quantity'] : '' }}</td>
            <td class="right nowrap">{{ $row['type'] === 'goods' ? $money($vat ? $row['unit_net'] : $row['unit']) : '' }}</td>
            @if ($vat)<td class="right nowrap">{{ $row['rate'] === null ? '' : $number($row['rate']) . "\u{00A0}%" }}</td><td class="right nowrap">{{ $row['rate'] === null ? '' : $money($row['net']) }}</td>@endif
            <td class="right nowrap">{{ $money($row['total']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@elseif (!$isCredit)
<p style="margin: 14pt 0 0;">{{ str_replace('{order}', $d['order_number'], $l['received']) }}</p>
@endif

<table class="sum">
    <tr>
        <td style="width: 54%; padding-right: 18pt;">
            @if ($vat)
            <table class="rows" style="margin-top: 0;">
                <thead><tr><th>{{ $l['vat_recap'] }}</th><th class="right">{{ $l['base'] }}</th><th class="right">{{ $l['vat'] }}</th><th class="right">{{ $l['with_vat'] }}</th></tr></thead>
                <tbody>
                @forelse ($d['vat'] as $row)
                    <tr><td>{{ $number($row['rate']) }}&nbsp;%</td><td class="right nowrap">{{ $money($row['base']) }}</td><td class="right nowrap">{{ $money($row['vat']) }}</td><td class="right nowrap">{{ $money($row['gross']) }}</td></tr>
                @empty
                    <tr><td>–</td><td class="right nowrap">{{ $money(0) }}</td><td class="right nowrap">{{ $money(0) }}</td><td class="right nowrap">{{ $money(0) }}</td></tr>
                @endforelse
                @foreach ($czk['vat'] ?? [] as $i => $row)
                    <tr><td class="nowrap">{{ $number($d['vat'][$i]['rate']) }}&nbsp;% {{ $l['in_czk'] }}</td><td class="right nowrap">{{ $inCzk($row['base']) }}</td><td class="right nowrap">{{ $inCzk($row['vat']) }}</td><td class="right nowrap">{{ $inCzk($row['gross']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
            @if ($czk && $czk['vat'])<div class="muted small" style="margin-top: 4pt;">{{ $rateText($czk) }}</div>@endif
            @endif
        </td>
        <td>
            <table class="facts">
                @if ($isInvoice && $d['before'])
                    <tr><td class="muted">{{ $l['goods_price'] }}</td><td class="right nowrap">{{ $money($d['price']) }}</td></tr>
                    @foreach ($d['before'] as $document)
                        <tr><td class="muted">{{ $l[$document['total'] < 0 ? 'corrected' : 'deducted'] }} {{ $document['number'] }}</td><td class="right nowrap">{{ $money(-$document['total']) }}</td></tr>
                    @endforeach
                @endif
                @if ($isCredit && $d['rounding'] != 0)<tr><td class="muted">{{ $l['rounding'] }}</td><td class="right nowrap">{{ $money($d['rounding']) }}</td></tr>@endif
                @if ($isInvoice && $d['paid'] && !$d['before'])<tr><td class="muted">{{ $l['paid'] }}</td><td class="right nowrap">{{ $money($invoice->total) }}</td></tr>@endif
                <tr class="total"><td>{{ $l[$isCredit ? 'difference' : 'grand_total'] }}</td><td class="right nowrap">{{ $money($invoice->total) }}</td></tr>
                @if ($isInvoice)<tr><td class="strong">{{ $l[$d['to_pay'] > 0 && $d['at_handover'] ? 'to_pay_handover' : 'to_pay'] }}</td><td class="right nowrap strong">{{ $money($d['to_pay']) }}</td></tr>@endif
            </table>
        </td>
    </tr>
</table>

<div class="small muted" style="margin-top: 18pt;">
    @if ($d['oss_country'])<div>{{ str_replace('{country}', $d['oss_country'], $l['oss']) }}</div>@endif
    @if ($d['note'])<div style="margin-top: 4pt;">{!! nl2br(e($d['note'])) !!}</div>@endif
    @if ($d['issued_by'])<div style="margin-top: 4pt;">{{ $l['issued_by'] }}: {{ $d['issued_by'] }}</div>@endif
</div>
</body>
</html>
