{{-- Satu bagian slip gaji: judul, baris komponen, dan jumlahnya. Butuh `$section`. --}}
<tr class="group">
    <td colspan="2">{{ $section['title'] }}</td>
</tr>
@foreach ($section['lines'] as $line)
    <tr>
        <td class="wrap">{{ $line['label'] }}</td>
        <td class="value">{{ $line['value'] }}</td>
    </tr>
@endforeach
<tr class="total">
    <td>{{ $section['total']['label'] }}</td>
    <td class="value">{{ $section['total']['value'] }}</td>
</tr>
