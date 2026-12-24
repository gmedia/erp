{{-- Pihak dokumen (kiri) dan rincian dokumen (kanan). Butuh `$document` dan `$t`; baris pihak yang tidak dimiliki jenis dokumennya dilewati. --}}
<table class="summary">
    <tr>
        <td class="wrap" style="padding-right: 8mm;">
            <div class="label">{{ $document->partyLabel }}</div>
            <div class="party-name">{{ $document->partyName }}</div>
            @if ($document->partyAddress ?? null)
                <div class="multiline">{{ $document->partyAddress }}</div>
            @endif
            @if ($document->partyTaxId ?? null)
                <div>{{ $t('label.tax_id') }}: {{ $document->partyTaxId }}</div>
            @endif
            @foreach ($document->partyFields ?? [] as $field)
                <div>{{ $field['label'] }}: {{ $field['value'] }}</div>
            @endforeach
            @if ($document->shipTo ?? null)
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
