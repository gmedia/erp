{{-- Berita acara insiden kebocoran data pribadi (#2282). Tidak boleh memuat data pribadi mentah. --}}
@php
    $t = fn(string $key): string => \App\Support\LocaleJsonTranslator::get('document_pdf.' . $key, [], $locale);
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">

<head>
    @include('pdf.partials.head')
</head>

<body>
    @include('pdf.partials.letterhead')

    <div class="block wrap">{{ __('personal_data_incident.pdf.statement') }}</div>

    <table class="block details">
        @foreach ($details as $label => $value)
            <tr>
                <td class="muted" style="width: 48mm;">{{ $label }}</td>
                <td class="wrap">{{ $value }}</td>
            </tr>
        @endforeach
    </table>

    <div class="block heading">{{ __('personal_data_incident.pdf.summary') }}</div>
    <div class="wrap">{{ $incident->summary }}</div>

    <div class="block heading">{{ __('personal_data_incident.pdf.containment_actions') }}</div>
    <div class="wrap">{{ $incident->containment_actions ?: '-' }}</div>

    <div class="block heading">{{ __('personal_data_incident.pdf.closure_notes') }}</div>
    <div class="wrap">{{ $incident->closure_notes ?: '-' }}</div>

    <div class="block muted">{{ __('personal_data_incident.pdf.disclaimer') }}</div>

    @include('pdf.partials.signatures', [
        'labels' => [
            __('personal_data_incident.pdf.sign_initiator'),
            __('personal_data_incident.pdf.sign_approver'),
        ],
        'signerIndex' => -1,
    ])
</body>

</html>
