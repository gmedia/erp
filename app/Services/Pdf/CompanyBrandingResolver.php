<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Domain\Company\CompanyScopeResolver;
use App\DTOs\Pdf\CompanyBranding;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Setting;
use App\Support\BrandingStorage;
use DOMDocument;
use Throwable;

/**
 * Identitas perusahaan untuk kop PDF, seluruhnya dari data (tidak ada nama perusahaan di kode).
 *
 * Logo dibaca dari `BrandingStorage` lalu disisipkan sebagai data URI; kegagalan apa pun (berkas hilang/rusak/GD
 * gagal) jatuh mulus ke monogram inisial perusahaan, tidak pernah 500.
 */
final class CompanyBrandingResolver
{
    private const MAX_LOGO_BYTES = 2_097_152;

    private const MAX_SVG_BYTES = 262_144;

    public function __construct(private readonly CompanyScopeResolver $companies) {}

    /**
     * Alamat, telepon, dan email di Pengaturan bersifat global dan milik perusahaan default. Perusahaan lain tidak
     * memakainya, supaya dokumennya tidak mencantumkan alamat badan hukum yang berbeda; alamatnya diambil dari cabang.
     */
    public function resolve(?Company $company, ?Branch $branch = null): CompanyBranding
    {
        $name = $this->name($company);
        $legalName = $this->text($company?->legal_name);
        $usesGlobalContact = $company === null || $company->id === $this->companies->defaultCompanyId();

        return new CompanyBranding(
            name: $name,
            monogram: $this->monogram($name),
            logoDataUri: $this->logoDataUri($company),
            legalName: $legalName === $name ? null : $legalName,
            address: ($usesGlobalContact ? $this->setting('company_address') : null) ?? $this->text($branch?->tax_address),
            phone: $usesGlobalContact ? $this->setting('company_phone') : null,
            email: $usesGlobalContact ? $this->setting('company_email') : null,
            taxId: $this->text($company?->tax_id) ?? $this->text($branch?->npwp_16),
        );
    }

    private function name(?Company $company): string
    {
        return $this->text($company?->name)
            ?? $this->setting('company_name')
            ?? (string) config('app.name');
    }

    private function setting(string $key): ?string
    {
        return $this->text(Setting::get($key));
    }

    private function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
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
