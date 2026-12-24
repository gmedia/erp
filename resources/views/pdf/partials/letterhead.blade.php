{{-- Kop perusahaan dan kaki halaman. Butuh `$branding`, `$document` (title, number), dan `$t`. --}}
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
            @if ($branding->website)
                <div>{{ $t('label.website') }}: {{ $branding->website }}</div>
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
