@php
    /** @var \App\DTOs\Pdf\CompanyBranding $branding */
    /** @var \App\DTOs\Pdf\TabularDocument $document */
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
                @foreach ($document->columns as $column)
                    <th class="{{ $column['numeric'] ? 'num' : '' }}" style="width: {{ $column['width'] }}%;">
                        {{ $column['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($document->rows as $row)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    @foreach ($row as $index => $cell)
                        <td class="{{ $document->columns[$index]['numeric'] ? 'num' : 'wrap' }}">
                            {{ $cell['text'] }}
                            @if ($cell['detail'])
                                <div class="muted multiline">{{ $cell['detail'] }}</div>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($document->columns) + 1 }}" class="muted">{{ $document->emptyText }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if ($document->grandTotal)
        <table class="totals nobreak">
            @foreach ($document->totals as $total)
                <tr>
                    <td class="muted">{{ $total['label'] }}</td>
                    <td class="value">{{ $total['value'] }}</td>
                </tr>
            @endforeach
            <tr class="grand">
                <td>{{ $document->grandTotal['label'] }}</td>
                <td class="value">{{ $document->grandTotal['value'] }}</td>
            </tr>
        </table>
    @endif

    @if ($document->notes)
        <div class="block wrap">
            <div class="heading">{{ $t('label.notes') }}</div>
            <div class="multiline">{{ $document->notes }}</div>
        </div>
    @endif

    @include('pdf.partials.signatures', [
        'labels' => $document->signatures,
        'signerIndex' => $document->signerIndex,
    ])
</body>

</html>
