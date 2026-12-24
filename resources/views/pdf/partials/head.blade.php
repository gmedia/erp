{{-- Kepala dan gaya bersama semua dokumen PDF ber-kop. Butuh `$document` (title, number). --}}
<meta charset="UTF-8">
<title>{{ $document->title }} {{ $document->number }}</title>
<style>
    @page {
        margin: 14mm 14mm 20mm 14mm;
    }

    body {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 8.5pt;
        line-height: 1.35;
        color: #1e293b;
    }

    table {
        border-collapse: collapse;
        width: 100%;
    }

    td,
    th {
        vertical-align: top;
    }

    .footer {
        position: fixed;
        bottom: -12mm;
        left: 0;
        right: 0;
        height: 8mm;
        border-top: 1px solid #cbd5e1;
        padding-top: 1.5mm;
        font-size: 7pt;
        color: #64748b;
    }

    .page-number:after {
        content: counter(page);
    }

    .letterhead {
        border-bottom: 1.5px solid #0f172a;
    }

    .letterhead td {
        padding-bottom: 4mm;
    }

    .logo {
        width: 22mm;
    }

    .logo img {
        max-width: 19mm;
        max-height: 19mm;
    }

    .monogram {
        width: 15mm;
        height: 11mm;
        padding-top: 4mm;
        line-height: 1;
        background: #0f172a;
        color: #ffffff;
        text-align: center;
        font-size: 13pt;
        font-weight: bold;
    }

    .company {
        font-size: 12pt;
        font-weight: bold;
        color: #0f172a;
    }

    .title {
        width: 62mm;
        text-align: right;
        font-size: 14pt;
        font-weight: bold;
        color: #0f172a;
    }

    .title .number {
        font-size: 9pt;
        font-weight: normal;
        color: #475569;
    }

    .muted {
        color: #64748b;
    }

    .multiline {
        white-space: pre-line;
    }

    .wrap {
        word-wrap: break-word;
    }

    .summary {
        margin-top: 5mm;
    }

    .summary .label {
        font-size: 7.5pt;
        color: #64748b;
    }

    .party-name {
        font-size: 9.5pt;
        font-weight: bold;
        color: #0f172a;
    }

    .details td {
        padding: 0 0 0.8mm 0;
    }

    .details .value {
        text-align: right;
    }

    .lines {
        margin-top: 6mm;
        table-layout: fixed;
    }

    .lines th {
        background: #0f172a;
        color: #ffffff;
        font-size: 7.5pt;
        text-align: left;
        padding: 1.6mm 1.5mm;
    }

    .lines td {
        border-bottom: 1px solid #e2e8f0;
        padding: 1.6mm 1.5mm;
        font-size: 8pt;
    }

    .lines tr {
        page-break-inside: avoid;
    }

    .lines .num {
        text-align: right;
    }

    .totals {
        width: 82mm;
        margin-top: 3mm;
        margin-left: 100mm;
    }

    .totals td {
        padding: 0.9mm 1.5mm;
    }

    .totals .value {
        text-align: right;
    }

    .totals .grand td {
        border-top: 1.5px solid #0f172a;
        font-size: 10pt;
        font-weight: bold;
        color: #0f172a;
        padding-top: 1.8mm;
    }

    .totals .included td {
        font-size: 7.5pt;
        color: #64748b;
    }

    .section .group td {
        padding-top: 4mm;
        border-bottom: 1px solid #0f172a;
        font-weight: bold;
        color: #0f172a;
    }

    .section td {
        padding: 1.2mm 1.5mm;
        border-bottom: 1px solid #e2e8f0;
    }

    .section .value {
        width: 45mm;
        text-align: right;
    }

    .section .total td {
        font-weight: bold;
    }

    .net-pay {
        margin-top: 5mm;
        background: #0f172a;
        color: #ffffff;
    }

    .net-pay td {
        padding: 2.5mm 1.5mm;
        font-size: 11pt;
        font-weight: bold;
    }

    .net-pay .value {
        text-align: right;
    }

    .block {
        margin-top: 5mm;
    }

    .block .heading {
        font-weight: bold;
        color: #0f172a;
    }

    .signatures {
        margin-top: 8mm;
        page-break-inside: avoid;
    }

    .signatures .box {
        width: 62mm;
        text-align: center;
    }

    .signatures .space {
        height: 17mm;
    }

    .signatures .space img {
        margin-top: 1mm;
        max-width: 50mm;
        max-height: 15mm;
    }

    .signatures .signer {
        font-weight: bold;
        color: #0f172a;
    }

    .signatures .line {
        border-top: 1px solid #475569;
        padding-top: 1mm;
        font-size: 7.5pt;
        color: #64748b;
    }

    .nobreak {
        page-break-inside: avoid;
    }
</style>
