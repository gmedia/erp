<?php

declare(strict_types=1);

namespace App\Actions\BusinessHealthCheck;

use App\Models\BusinessHealthCheck;
use App\Models\Company;
use App\Models\Setting;
use App\Services\BusinessHealthCheck\BhcBenchmarkRegistry;
use App\Support\BrandingStorage;
use DOMDocument;
use Dompdf\Dompdf;
use Dompdf\Options;
use Throwable;

/**
 * Render laporan Business Health Check menjadi PDF A4 untuk rapat direksi (BHC-PR6, #1225; blueprint §7.2/§8.2 Gate #5).
 *
 * Opsi Dompdf TERKUNCI: `isRemoteEnabled=false` (tidak ada koneksi keluar/SSRF), `isPhpEnabled=false`, dan
 * `chroot=base_path('public')`. Logo dibaca dari `BrandingStorage` lalu disisipkan sebagai data URI; kegagalan apa pun
 * (berkas hilang/rusak/GD gagal) jatuh mulus ke monogram inisial perusahaan, tidak pernah 500. Seluruh teks bebas
 * (judul, narasi) di-escape oleh Blade.
 */
final class ExportBusinessHealthCheckPdfAction
{
    private const MAX_LOGO_BYTES = 2_097_152;

    private const MAX_SVG_BYTES = 262_144;

    public function __construct(private readonly BhcBenchmarkRegistry $benchmarks) {}

    public static function makeOptions(): Options
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot(base_path('public'));
        $options->setDefaultFont('DejaVu Sans');
        $options->setTempDir(sys_get_temp_dir());

        return $options;
    }

    public function execute(BusinessHealthCheck $check, ?string $locale = null): string
    {
        $locale = $this->resolveLocale($locale);
        $company = Company::query()->find($check->company_id);
        $companyName = $this->companyName($company);

        $html = view('pdf.business-health-check', [
            'check' => $check,
            'locale' => $locale,
            'companyName' => $companyName,
            'monogram' => $this->monogram($companyName),
            'logoDataUri' => $this->logoDataUri($company),
            'branchName' => $check->branch()->value('name'),
            'benchmarks' => $this->benchmarks,
            'profileName' => $this->benchmarks->profileName($check->industry_benchmark_profile, $locale),
            't' => fn (string $key, array $params = []): string => (string) trans('business_health_check.pdf.' . $key, $params, $locale),
            'label' => fn (string $key, array $params = []): string => $this->benchmarks->text($key, $params, $locale),
        ])->render();

        $dompdf = new Dompdf(self::makeOptions());
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    private function resolveLocale(?string $locale): string
    {
        $locale ??= app()->getLocale();

        return str_starts_with($locale, 'en') ? 'en' : 'id';
    }

    private function companyName(?Company $company): string
    {
        $name = $company === null ? '' : trim((string) $company->name);

        if ($name === '') {
            $name = trim((string) Setting::get('company_name', ''));
        }

        return $name !== '' ? $name : (string) config('app.name');
    }

    private function monogram(string $name): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = '';
        foreach (array_slice($words, 0, 2) as $word) {
            $initials .= mb_substr($word, 0, 1);
        }

        return mb_strtoupper($initials !== '' ? $initials : '?');
    }

    /**
     * Data URI logo yang aman untuk Dompdf, atau null (monogram) bila apa pun gagal.
     */
    private function logoDataUri(?Company $company): ?string
    {
        try {
            $path = $company?->logo_path;
            if (! is_string($path) || $path === '') {
                $fallback = Setting::get('company_logo_path');
                $path = is_string($fallback) ? $fallback : null;
            }
            if ($path === null || $path === '' || str_contains($path, '..')) {
                return null;
            }

            $disk = BrandingStorage::disk();
            if (! $disk->exists($path)) {
                return null;
            }

            $bytes = $disk->get($path);
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_LOGO_BYTES) {
                return null;
            }

            return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'svg' => $this->svgDataUri($bytes),
                'webp' => $this->webpDataUri($bytes),
                'png' => $this->rasterDataUri($bytes, 'image/png'),
                'jpg', 'jpeg' => $this->rasterDataUri($bytes, 'image/jpeg'),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * SVG hanya diterima bila kecil, berbentuk `<svg`, dan tanpa konstruk aktif/eksternal; MIME dipaksa `image/svg+xml`.
     */
    private function svgDataUri(string $bytes): ?string
    {
        if (strlen($bytes) > self::MAX_SVG_BYTES || ! preg_match('/<svg[\s>]/i', $bytes)) {
            return null;
        }
        if (preg_match('/<!(?:DOCTYPE|ENTITY)|<script|<foreignObject|<iframe|<\?php|javascript:/i', $bytes)) {
            return null;
        }
        // Referensi href hanya boleh ke fragmen lokal (#id); URL/berkas eksternal ditolak.
        if (preg_match_all('/href\s*=\s*["\']\s*([^"\']*)["\']/i', $bytes, $matches)) {
            foreach ($matches[1] as $target) {
                if (! str_starts_with(trim($target), '#')) {
                    return null;
                }
            }
        }
        if (preg_match('/url\(\s*["\']?\s*(?!#)/i', $bytes)) {
            return null;
        }

        // Well-formedness: SVG rusak/terpotong tidak boleh dipaksa masuk Dompdf; jatuh ke monogram.
        $dom = new DOMDocument;
        $loaded = $dom->loadXML($bytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (! $loaded || strtolower((string) $dom->documentElement?->localName) !== 'svg') {
            return null;
        }

        return 'data:image/svg+xml;base64,' . base64_encode($bytes);
    }

    private function webpDataUri(string $bytes): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagepng')) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $written = false;
        ob_start();
        try {
            $written = @imagepng($image);
        } finally {
            $png = (string) ob_get_clean();
        }
        imagedestroy($image);

        return $written && $png !== '' ? 'data:image/png;base64,' . base64_encode($png) : null;
    }

    /**
     * Raster hanya diterima bila isinya benar-benar gambar dengan MIME yang cocok (bukan sekadar ekstensi).
     */
    private function rasterDataUri(string $bytes, string $expectedMime): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info['mime'] !== $expectedMime) {
            return null;
        }

        return 'data:' . $expectedMime . ';base64,' . base64_encode($bytes);
    }
}
