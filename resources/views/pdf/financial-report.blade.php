@php
    /** @var \App\DTOs\Pdf\CompanyBranding $branding */
    /** @var \App\DTOs\Pdf\FinancialReportDocument $document */
    $t = fn(string $key): string => \App\Support\LocaleJsonTranslator::get('document_pdf.' . $key, [], $locale);
    // Tabel sangat panjang dipecah: Dompdf menata ulang seluruh sisa tabel di setiap halaman, jadi waktu dan memorinya
    // tumbuh kuadratik. Setiap pecahan mengulang judul kolom, sama seperti di awal halaman baru.
    $rowsPerTable = 100;
    $cellClass = fn(string $kind, string $cell, int $depth): string => match ($kind) {
        'amount', 'percent' => preg_match('/^-\d/', $cell) === 1 ? 'num neg' : 'num',
        'name' => 'depth-' . min($depth, 10),
        default => '',
    };
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">

<head>
    @include('pdf.partials.head')
    <style>
        .filters {
            margin-top: 4mm;
        }

        .filters td {
            padding: 0 4mm 0.8mm 0;
        }

        .filters .muted {
            width: 34mm;
        }

        .report {
            margin-top: 5mm;
            table-layout: fixed;
            font-size: 7.5pt;
        }

        .continued {
            margin-top: 0;
            page-break-before: always;
        }

        .new-page {
            page-break-before: always;
        }

        .report th {
            text-align: left;
            padding: 1.2mm;
            background: #0f172a;
            color: #ffffff;
            word-wrap: break-word;
        }

        .report .sizer {
            padding: 0;
            background: #ffffff;
            font-size: 0;
            line-height: 0;
        }

        .report .heading {
            padding: 0 0 1.2mm 0;
            background: #ffffff;
            color: #0f172a;
            font-size: 9.5pt;
        }

        .report td {
            padding: 1mm 1.2mm;
            border-bottom: 1px solid #e2e8f0;
            word-wrap: break-word;
        }

        .report tr {
            page-break-inside: avoid;
        }

        .report .num {
            text-align: right;
        }

        .report .neg {
            color: #b91c1c;
        }

        .report .group td,
        .report .total td,
        .report .grand td {
            font-weight: bold;
            color: #0f172a;
        }

        .report .total td {
            border-top: 1px solid #0f172a;
        }

        .report .grand td {
            border-top: 1px solid #0f172a;
            background: #f1f5f9;
        }

        .report .total .neg,
        .report .group .neg,
        .report .grand .neg {
            color: #b91c1c;
        }

        @for ($depth = 1; $depth <= 10; $depth++)
            .report .depth-{{ $depth }} {
                padding-left: {{ 1.2 + 3.5 * $depth }}mm;
            }
        @endfor
    </style>
</head>

<body>
    @include('pdf.partials.letterhead')

    <table class="filters">
        @foreach (array_chunk($document->details, 2) as $pair)
            <tr>
                @foreach ($pair as $detail)
                    <td class="muted">{{ $detail['label'] }}</td>
                    <td class="wrap">{{ $detail['value'] }}</td>
                @endforeach
            </tr>
        @endforeach
    </table>

    @if ($document->note)
        <div class="block muted">{{ $document->note }}</div>
    @endif

    @foreach ($document->tables as $table)
        @php
            $columns = $table['columns'];
            $tableWidth = array_sum(array_column($columns, 'width'));
            $hasLabels = implode('', array_column($columns, 'label')) !== '';
        @endphp
        @foreach (array_chunk($table['rows'], $rowsPerTable) ?: [[]] as $rows)
            <table
                class="report {{ $loop->first ? '' : 'continued' }} {{ $loop->first && $table['new_page'] ? 'new-page' : '' }}">
                <thead>
                    {{-- Pada tabel `fixed`, Dompdf hanya membaca lebar persen di baris pertama; judul di bawahnya memakai colspan. --}}
                    <tr>
                        @foreach ($columns as $column)
                            <th class="sizer" style="width: {{ round((100 * $column['width']) / $tableWidth, 3) }}%;"></th>
                        @endforeach
                    </tr>
                    @if ($loop->first)
                        <tr>
                            <th class="heading" colspan="{{ count($columns) }}">{{ $table['title'] }}</th>
                        </tr>
                    @endif
                    @if ($hasLabels)
                        <tr>
                            @foreach ($columns as $column)
                                <th class="{{ in_array($column['kind'], ['amount', 'percent'], true) ? 'num' : '' }}">
                                    {{ $column['label'] }}</th>
                            @endforeach
                        </tr>
                    @endif
                </thead>
                <tbody>
                    @if ($loop->first && $table['empty'])
                        <tr>
                            <td colspan="{{ count($columns) }}" class="muted">{{ $table['empty'] }}</td>
                        </tr>
                    @endif
                    @foreach ($rows as $row)
                        <tr class="{{ $row['style'] }}">
                            @foreach ($row['cells'] as $index => $cell)
                                <td class="{{ $cellClass($columns[$index]['kind'], $cell, $row['depth']) }}">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endforeach
    @endforeach
</body>

</html>
