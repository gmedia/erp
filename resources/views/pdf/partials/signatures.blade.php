{{-- Kotak tanda tangan. Butuh `$labels` (dua atau tiga label), `$signerIndex` (kotak perusahaan penerbit), `$branding`, dan `$t`. Kotak lain, juga kotak perusahaan tanpa data penanda tangan, tetap kosong untuk diisi tangan. --}}
<table class="signatures">
    <tr>
        @foreach ($labels as $label)
            @if (!$loop->first)
                <td></td>
            @endif
            <td class="box" @if (count($labels) > 2) style="width: 54mm;" @endif>
                {{ $label }}
                <div class="space">
                    @if ($loop->index === $signerIndex && $branding->signatureDataUri)
                        <img src="{{ $branding->signatureDataUri }}" alt="">
                    @endif
                </div>
                <div class="line">
                    @if ($loop->index === $signerIndex && $branding->signerName)
                        <div class="signer">{{ $branding->signerName }}</div>
                    @else
                        {{ $t('label.name_and_date') }}
                    @endif
                    @if ($loop->index === $signerIndex && $branding->signerTitle)
                        <div>{{ $branding->signerTitle }}</div>
                    @endif
                </div>
            </td>
        @endforeach
    </tr>
</table>
