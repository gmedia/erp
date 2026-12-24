@php
    /** @var \App\DTOs\Pdf\CompanyBranding $branding */
    /** @var \App\DTOs\Pdf\BusinessDocument $document */
    $t = fn(string $key): string => \App\Support\LocaleJsonTranslator::get('document_pdf.' . $key, [], $locale);
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">

<head>
    @include('pdf.partials.head')
</head>

<body>
    @include('pdf.partials.letterhead')
    @include('pdf.partials.summary')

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

    @include('pdf.partials.signatures', [
        'labels' => [$t('label.prepared_by'), $t('label.approved_by')],
        'signerIndex' => 1,
    ])
</body>

</html>
