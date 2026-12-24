@php
    /** @var \App\DTOs\Pdf\CompanyBranding $branding */
    /** @var \App\DTOs\Pdf\PayslipDocument $document */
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

    <table class="section">
        @foreach ($document->sections as $section)
            @include('pdf.partials.payslip-section', ['section' => $section])
        @endforeach
    </table>

    <table class="net-pay nobreak">
        <tr>
            <td>{{ $document->netPay['label'] }}</td>
            <td class="value">{{ $document->netPay['value'] }}</td>
        </tr>
    </table>

    @if ($document->employerContributions)
        <table class="section">
            @include('pdf.partials.payslip-section', ['section' => $document->employerContributions])
        </table>
        <div class="muted">{{ $t('payslip.employer_note') }}</div>
    @endif
</body>

</html>
