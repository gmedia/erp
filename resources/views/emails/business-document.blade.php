{{-- HTML biasa, bukan markdown mail: pesan pengguna tidak boleh ditafsirkan sebagai tautan atau format. --}}
<!DOCTYPE html>
<html lang="{{ $locale }}">

<head>
    <meta charset="UTF-8">
    <title>{{ $title }} {{ $number }}</title>
</head>

<body
    style="margin: 0; padding: 24px; font-family: Arial, sans-serif; font-size: 14px; line-height: 1.5; color: #1e293b;">
    <p style="margin: 0 0 16px;">
        @foreach ($messageLines as $line)
            {{ $line }}@if (!$loop->last)
                <br>
            @endif
        @endforeach
    </p>
    <p style="margin: 0; padding-top: 16px; border-top: 1px solid #cbd5e1; color: #64748b;">
        {{ $companyName }}<br>
        {{ $title }} {{ $number }}
    </p>
</body>

</html>
