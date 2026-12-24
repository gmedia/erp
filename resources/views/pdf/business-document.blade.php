@php
    /** @var \App\DTOs\Pdf\CompanyBranding $branding */
    /** @var \App\DTOs\Pdf\BusinessDocument $document */
    $t = fn(string $key): string => \App\Support\LocaleJsonTranslator::get('document_pdf.' . $key, [], $locale);
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">

<head>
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

        .signatures .line {
            margin-top: 17mm;
            border-top: 1px solid #475569;
            padding-top: 1mm;
            font-size: 7.5pt;
            color: #64748b;
        }

        .nobreak {
            page-break-inside: avoid;
        }
    </style>
</head>

<body>
    <div class="footer">
        <table>
            <tr>
                <td>{{ $branding->name }} - {{ $document->title }} {{ $document->number }}</td>
                <td style="width: 30mm; text-align: right;">{{ $t('label.page') }} <span class="page-number"></span></td>
            </tr>
        </table>
    </div>

    <table class="letterhead">
        <tr>
            <td class="logo">
                @if ($branding->logoDataUri)
                    <img src="{{ $branding->logoDataUri }}" alt="">
                @else
                    <div class="monogram">{{ $branding->monogram }}</div>
                @endif
            </td>
            <td class="wrap">
                <div class="company">{{ $branding->name }}</div>
                @if ($branding->legalName)
                    <div>{{ $branding->legalName }}</div>
                @endif
                @if ($branding->address)
                    <div class="multiline">{{ $branding->address }}</div>
                @endif
                @if ($branding->phone)
                    <div>{{ $t('label.phone') }}: {{ $branding->phone }}</div>
                @endif
                @if ($branding->email)
                    <div>{{ $t('label.email') }}: {{ $branding->email }}</div>
                @endif
                @if ($branding->taxId)
                    <div>{{ $t('label.tax_id') }}: {{ $branding->taxId }}</div>
                @endif
            </td>
            <td class="title">
                {{ $document->title }}
                <div class="number">{{ $document->number }}</div>
            </td>
        </tr>
    </table>

    <table class="summary">
        <tr>
            <td class="wrap" style="padding-right: 8mm;">
                <div class="label">{{ $document->partyLabel }}</div>
                <div class="party-name">{{ $document->partyName }}</div>
                @if ($document->partyAddress)
                    <div class="multiline">{{ $document->partyAddress }}</div>
                @endif
                @if ($document->partyTaxId)
                    <div>{{ $t('label.tax_id') }}: {{ $document->partyTaxId }}</div>
                @endif
                @if ($document->shipTo)
                    <div class="label" style="margin-top: 3mm;">{{ $t('label.ship_to') }}</div>
                    <div class="multiline">{{ $document->shipTo }}</div>
                @endif
            </td>
            <td style="width: 74mm;">
                <table class="details">
                    @foreach ($document->details as $detail)
                        <tr>
                            <td class="muted">{{ $detail['label'] }}</td>
                            <td class="value">{{ $detail['value'] }}</td>
                        </tr>
                    @endforeach
                </table>
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th style="width: 5%;">{{ $t('column.number') }}</th>
                <th style="width: 31%;">{{ $t('column.description') }}</th>
                <th class="num" style="width: 8%;">{{ $t('column.quantity') }}</th>
                <th style="width: 8%;">{{ $t('column.unit') }}</th>
                <th class="num" style="width: 15%;">{{ $t('column.unit_price') }}</th>
                <th class="num" style="width: 7%;">{{ $t('column.discount') }}</th>
                <th class="num" style="width: 9%;">{{ $t('column.tax') }}</th>
                <th class="num" style="width: 17%;">{{ $t('column.line_total') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($document->lines as $line)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td class="wrap">
                        <div class="multiline">{{ $line['description'] }}</div>
                        @if ($line['detail'])
                            <div class="muted multiline">{{ $line['detail'] }}</div>
                        @endif
                    </td>
                    <td class="num">{{ $line['quantity'] }}</td>
                    <td class="wrap">{{ $line['unit'] }}</td>
                    <td class="num">{{ $line['unit_price'] }}</td>
                    <td class="num">{{ $line['discount'] }}</td>
                    <td class="num">{{ $line['tax'] }}</td>
                    <td class="num">{{ $line['line_total'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="muted">{{ $t('empty_items') }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <table class="totals nobreak">
        @foreach ($document->totals as $total)
            <tr>
                <td class="muted">{{ $total['label'] }}</td>
                <td class="value">{{ $total['value'] }}</td>
            </tr>
        @endforeach
        <tr class="grand">
            <td>{{ $t('total.grand_total') }}</td>
            <td class="value">{{ $document->grandTotal }}</td>
        </tr>
        @if ($document->taxIncluded)
            <tr class="included">
                <td>{{ $t('total.tax_included') }}</td>
                <td class="value">{{ $document->taxIncluded }}</td>
            </tr>
        @endif
    </table>

    @if ($document->paymentTerms)
        <div class="block wrap">
            <div class="heading">{{ $t('label.payment_terms') }}</div>
            <div class="multiline">{{ $document->paymentTerms }}</div>
        </div>
    @endif
    @if ($document->notes)
        <div class="block wrap">
            <div class="heading">{{ $t('label.notes') }}</div>
            <div class="multiline">{{ $document->notes }}</div>
        </div>
    @endif

    <table class="signatures">
        <tr>
            <td class="box">
                {{ $t('label.prepared_by') }}
                <div class="line">{{ $t('label.name_and_date') }}</div>
            </td>
            <td></td>
            <td class="box">
                {{ $t('label.approved_by') }}
                <div class="line">{{ $t('label.name_and_date') }}</div>
            </td>
        </tr>
    </table>
</body>

</html>
