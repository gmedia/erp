<?php

namespace App\Support\Uploads;

use App\Models\ChunkedUpload;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Aturan validasi SVG aman (CWE-79) di atas SafeSvgValidator.
 *
 * - `forUploadToken()`: nilai adalah token chunk upload; berkas temp dibaca dan diperiksa
 *   hanya bila SVG (ekstensi .svg / MIME image/svg+xml). Berkas non-SVG dilewati.
 * - `forInlineMarkup()`: nilai adalah markup SVG mentah (mis. `company_logo_svg`).
 */
final class SafeSvgRule implements ValidationRule
{
    private function __construct(private readonly bool $isUploadToken) {}

    public static function forUploadToken(): self
    {
        return new self(true);
    }

    public static function forInlineMarkup(): self
    {
        return new self(false);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $contents = $this->isUploadToken ? $this->svgContentsOfToken($value) : $value;

        // null = bukan SVG (token non-SVG) atau token tak terbaca (ditangani UploadTokenRule).
        if ($contents === null) {
            return;
        }

        if (! SafeSvgValidator::isSafe($contents)) {
            $fail(__('upload.svg_unsafe'));
        }
    }

    private function svgContentsOfToken(string $uploadId): ?string
    {
        $upload = ChunkedUpload::query()->find($uploadId);

        if ($upload === null || ! is_string($upload->stored_path) || $upload->stored_path === '') {
            return null;
        }

        $isSvg = UploadPurposePolicy::extensionOf((string) $upload->original_name) === 'svg'
            || $upload->mime_type === 'image/svg+xml';

        if (! $isSvg) {
            return null;
        }

        try {
            $contents = Storage::disk(config('uploads.disk'))->get($upload->stored_path);
        } catch (Throwable) {
            // Gagal baca disk bukan celah XSS: isi sudah divalidasi saat complete
            // (CompleteChunkedUploadAction) dan kegagalan penyimpanan ditangani saat promosi.
            return null;
        }

        return is_string($contents) ? $contents : null;
    }
}
