{{--
    @file legal-document.blade.php
    @path resources/views/pdf/legal-document.blade.php
    @project JS web-platform
    @author JS
    @created 2026
    @description A published version of a legal document for the PDF (LegalDocumentPdf). Everything is escaped,
    $inline returns escaped lines with links.
--}}
<!DOCTYPE html>
<html lang="{{ $htmlLang }}">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { margin: 48pt 48pt 60pt; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; line-height: 1.5; color: #18181b; }
    h1 { font-size: 18pt; line-height: 1.2; margin: 0 0 4pt; }
    h2 { font-size: 11pt; line-height: 1.3; margin: 16pt 0 5pt; page-break-after: avoid; }
    p { margin: 0 0 6pt; }
    ul { margin: 0 0 6pt; padding-left: 14pt; }
    li { margin-bottom: 3pt; }
    a { color: #18181b; }
    .head { color: #5f5f67; border-bottom: 0.75pt solid #d4d4d8; padding-bottom: 8pt; }
</style>
</head>
<body>
<h1>{{ $title }}</h1>
<div class="head">
@if ($company)
{{ $company }}<br>
@endif
{{ $state }}
</div>
@foreach ($sections as $i => $section)
<h2>{{ $numbered ? ($i + 1) . '. ' : '' }}{{ $section['heading'] }}</h2>
@foreach ($section['blocks'] as $block)
@if ($block['kind'] === 'ul')
<ul>
@foreach ($block['lines'] as $line)
<li>{{ $inline([$line]) }}</li>
@endforeach
</ul>
@else
<p>{{ $inline($block['lines']) }}</p>
@endif
@endforeach
@endforeach
</body>
</html>
