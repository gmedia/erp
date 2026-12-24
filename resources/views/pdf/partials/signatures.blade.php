{{-- Kotak tanda tangan. Butuh `$labels` (dua atau tiga label) dan `$t`. --}}
<table class="signatures">
    <tr>
        @foreach ($labels as $label)
            @if (!$loop->first)
                <td></td>
            @endif
            <td class="box" @if (count($labels) > 2) style="width: 54mm;" @endif>
                {{ $label }}
                <div class="line">{{ $t('label.name_and_date') }}</div>
            </td>
        @endforeach
    </tr>
</table>
