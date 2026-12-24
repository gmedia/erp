<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\DTOs\Pdf\CompanyBranding;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Setting;
use App\Support\BrandingStorage;
use App\Support\ExportStorage;
use DOMDocument;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Identitas perusahaan untuk kop PDF, seluruhnya dari data (tidak ada nama perusahaan di kode).
 *
 * Logo dibaca dari disk branding publik, tanda tangan hanya dari disk privat (tanpa cadangan ke disk publik), lalu
 * disisipkan sebagai data URI. Kegagalan apa pun (berkas hilang/rusak/GD gagal) tidak pernah 500: logo jatuh ke monogram
 * inisial perusahaan, tanda tangan tidak dicetak.
 */
final class CompanyBrandingResolver
{
    private const MAX_IMAGE_BYTES = 2_097_152;

    private const MAX_SVG_BYTES = 262_144;

    /**
     * Sisi terpanjang PNG/WebP (piksel). Dompdf memisahkan kanal alfa PNG piksel demi piksel, sehingga hasil pindai
     * belasan megapiksel butuh puluhan detik per dokumen. 800 piksel masih sekitar 400 dpi pada lebar cetak 50 mm.
     */
    private const MAX_RASTER_SIDE = 800;

    /** Batas piksel yang boleh di-decode GD (4 byte per piksel), sekitar foto 12 megapiksel. */
    private const MAX_RASTER_PIXELS = 12_500_000;

    /**
     * Kontak perusahaan sendiri selalu didahulukan. Alamat, telepon, dan email di Pengaturan bersifat global dan milik
     * perusahaan default, jadi hanya perusahaan `is_default` yang boleh memakainya sebagai cadangan. Perusahaan lain
     * jatuh ke alamat pajak cabang, supaya dokumennya tidak mencantumkan kontak badan hukum yang berbeda.
     *
     * @param  bool  $withSigner  sertakan nama dan jabatan penanda tangan; hanya untuk dokumen yang punya kotak tanda tangan
     * @param  bool  $withSignatureImage  sertakan gambar tanda tangan; lihat {@see SignatureImageEligibility}
     */
    public function resolve(
        ?Company $company,
        ?Branch $branch = null,
        bool $withSigner = false,
        bool $withSignatureImage = false,
    ): CompanyBranding {
        $name = $this->name($company);
        $legalName = $this->text($company?->legal_name);
        $usesGlobalContact = $company === null || $company->is_default;
        $contact = fn (string $field): ?string => $this->text($company?->getAttribute($field))
            ?? ($usesGlobalContact ? $this->setting("company_{$field}") : null);

        return new CompanyBranding(
            name: $name,
            monogram: $this->monogram($name),
            logoDataUri: $this->logoDataUri($company),
            legalName: $legalName === $name ? null : $legalName,
            address: $contact('address') ?? $this->text($branch?->tax_address),
            phone: $contact('phone'),
            email: $contact('email'),
            taxId: $this->text($company?->tax_id) ?? $this->text($branch?->npwp_16),
            website: $this->text($company?->website),
            signerName: $withSigner ? $this->text($company?->pdf_signer_name) : null,
            signerTitle: $withSigner ? $this->text($company?->pdf_signer_title) : null,
            signatureDataUri: $withSignatureImage
                ? $this->imageDataUri($company?->pdf_signature_path, ExportStorage::privateDiskName())
                : null,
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

    private function logoDataUri(?Company $company): ?string
    {
        return $this->imageDataUri(
            $this->text($company?->logo_path) ?? $this->setting('company_logo_path'),
            BrandingStorage::diskName(),
        );
    }

    /**
     * Data URI gambar yang aman untuk Dompdf, atau null bila path kosong atau apa pun gagal.
     */
    private function imageDataUri(?string $path, string $diskName): ?string
    {
        try {
            if ($path === null || $path === '' || str_contains($path, '..')) {
                return null;
            }

            $disk = Storage::disk($diskName);
            if (! $disk->exists($path)) {
                return null;
            }

            $bytes = $disk->get($path);
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
                return null;
            }

            return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'svg' => $this->svgDataUri($bytes),
                'webp' => $this->reencodedPngDataUri($bytes, 'image/webp'),
                'png' => $this->pngDataUri($bytes),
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

        // Well-formedness: SVG rusak/terpotong tidak boleh dipaksa masuk Dompdf.
        $dom = new DOMDocument;
        $loaded = $dom->loadXML($bytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (! $loaded || strtolower((string) $dom->documentElement?->localName) !== 'svg') {
            return null;
        }

        return 'data:image/svg+xml;base64,' . base64_encode($bytes);
    }

    private function pngDataUri(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);

        return $info !== false && max($info[0], $info[1]) > self::MAX_RASTER_SIDE
            ? $this->reencodedPngDataUri($bytes, 'image/png')
            : $this->rasterDataUri($bytes, 'image/png');
    }

    /**
     * Decode lewat GD, perkecil bila perlu, lalu simpan sebagai PNG. Ukuran diperiksa dari header sebelum decode,
     * karena berkas kecil pun bisa berisi piksel yang menghabiskan memori.
     */
    private function reencodedPngDataUri(string $bytes, string $expectedMime): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagepng')) {
            return null;
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info['mime'] !== $expectedMime || $info[0] * $info[1] > self::MAX_RASTER_PIXELS) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        $image = $this->fitRaster($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        $written = false;
        ob_start();
        try {
            $written = @imagepng($image);
        } finally {
            $png = (string) ob_get_clean();
        }

        return $written && $png !== '' ? 'data:image/png;base64,' . base64_encode($png) : null;
    }

    private function fitRaster(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = self::MAX_RASTER_SIDE / max($width, $height);
        if ($scale >= 1) {
            return $image;
        }

        $fitWidth = max(1, (int) round($width * $scale));
        $fitHeight = max(1, (int) round($height * $scale));
        $fitted = imagecreatetruecolor($fitWidth, $fitHeight);
        imagealphablending($fitted, false);
        imagecopyresampled($fitted, $image, 0, 0, 0, 0, $fitWidth, $fitHeight, $width, $height);

        return $fitted;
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
