<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') == 'dark'])>

<head>
    <meta charset="utf-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1, viewport-fit=cover"
    >

    {{-- Inline script to detect system dark mode preference and apply it immediately --}}
    <script>
        (function() {
            const appearance = '{{ $appearance ?? 'system' }}';

            if (appearance === 'system') {
                const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                if (prefersDark) {
                    document.documentElement.classList.add('dark');
                }
            }
        })();
    </script>

    {{-- Inline style to set the HTML background color based on our theme in app.css --}}
    <style>
        html {
            background-color: oklch(1 0 0);
        }

        html.dark {
            background-color: oklch(0.145 0 0);
        }
    </style>

    @php
        $appCompanyName = $companyName ?? config('app.name', 'Laravel');
        $faviconUrl = $favicon['url'] ?? null;
        $faviconVersion = (string) ($favicon['version'] ?? '');
        $faviconVersionQuery = $faviconVersion === '' ? '' : 'v=' . rawurlencode($faviconVersion);
        $customFaviconUrl = $faviconUrl;
        $customFaviconType = null;
        $defaultFaviconSuffix = '';
        if ($faviconVersionQuery !== '') {
            $defaultFaviconSuffix = '?' . $faviconVersionQuery;
            if (is_string($customFaviconUrl)) {
                $customFaviconUrl .= (str_contains($customFaviconUrl, '?') ? '&' : '?') . $faviconVersionQuery;
            }
        }
        if (is_string($faviconUrl)) {
            $faviconExtension = strtolower(pathinfo((string) parse_url($faviconUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
            $customFaviconType = match ($faviconExtension) {
                'svg' => 'image/svg+xml',
                'png' => 'image/png',
                'ico' => 'image/x-icon',
                'webp' => 'image/webp',
                default => null,
            };
        }
    @endphp

    <title inertia>{{ $appCompanyName }}</title>

    <script>
        // Set company name in window before React loads
        window.__APP_COMPANY_NAME__ = '{{ $appCompanyName }}';
    </script>

    @if ($customFaviconUrl)
        <link rel="icon"
            href="{{ $customFaviconUrl }}"@if ($customFaviconType) type="{{ $customFaviconType }}" @endif>
    @else
        <link rel="icon" href="/asset-files/favicon.ico{{ $defaultFaviconSuffix }}" sizes="any">
        <link rel="icon" href="/favicon.svg{{ $defaultFaviconSuffix }}" type="image/svg+xml">
    @endif
    <link rel="apple-touch-icon" href="/icons/icon-192.png">
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="theme-color" content="#0f172a">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="{{ $appCompanyName }}">

    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('/sw.js').catch(() => {});
            });
        }
    </script>

    @viteReactRefresh
    @vite(['resources/js/app.tsx'])
</head>

<body class="font-sans antialiased">
    <div id="app"></div>
</body>

</html>
