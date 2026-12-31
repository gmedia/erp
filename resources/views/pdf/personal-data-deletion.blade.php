{{-- Berita acara penghapusan data pribadi (#2263). Tidak boleh memuat nilai data yang dihapus. --}}
@php
    $t = fn(string $key): string => \App\Support\LocaleJsonTranslator::get('document_pdf.' . $key, [], $locale);
    $columnNames = fn(array $columns): string => implode(', ', array_unique(array_map(fn(string $column): string => __('personal_data.column.' . $column), $columns)));
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">

<head>
    @include('pdf.partials.head')
</head>

<body>
    @include('pdf.partials.letterhead')

    <div class="block wrap">{{ __('personal_data.pdf.statement') }}</div>

    <table class="block details">
        @foreach ($details as $label => $value)
            <tr>
                <td class="muted" style="width: 45mm;">{{ $label }}</td>
                <td class="wrap">{{ $value }}</td>
            </tr>
        @endforeach
    </table>

    <div class="block heading">{{ __('personal_data.pdf.anonymised') }}</div>
    <table class="lines" style="margin-top: 1mm;">
        <thead>
            <tr>
                <th style="width: 32%;">{{ __('personal_data.pdf.data_group') }}</th>
                <th class="num" style="width: 12%;">{{ __('personal_data.pdf.rows') }}</th>
                <th style="width: 56%;">{{ __('personal_data.pdf.fields') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($result['anonymised'] as $item)
                <tr>
                    <td>{{ __('personal_data.table.' . $item['table']) }}</td>
                    <td class="num">{{ $item['rows'] }}</td>
                    <td class="wrap">{{ $item['deleted'] ? __('personal_data.pdf.access_removed') : $columnNames($item['columns']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="muted">
        {{ __('personal_data.pdf.audit_log', ['count' => $result['audit_log_rows']]) }}
        {{ __('personal_data.pdf.files', ['count' => $result['files']]) }}
    </div>

    <div class="block heading">{{ __('personal_data.pdf.kept') }}</div>
    <table class="lines" style="margin-top: 1mm;">
        <thead>
            <tr>
                <th style="width: 32%;">{{ __('personal_data.pdf.data_group') }}</th>
                <th class="num" style="width: 12%;">{{ __('personal_data.pdf.rows') }}</th>
                <th style="width: 56%;">{{ __('personal_data.pdf.reason') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($result['kept'] as $item)
                <tr>
                    <td>{{ __('personal_data.table.' . $item['table']) }}</td>
                    <td class="num">{{ $item['rows'] }}</td>
                    <td class="wrap">{{ __('personal_data.keep_reason.' . $item['reason']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="block muted">{{ __('personal_data.pdf.backup_note') }}</div>

    @include('pdf.partials.signatures', [
        'labels' => [__('personal_data.pdf.sign_approver'), __('personal_data.pdf.sign_executor')],
        'signerIndex' => -1,
    ])
</body>

</html>
