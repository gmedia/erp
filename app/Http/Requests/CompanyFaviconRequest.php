<?php

namespace App\Http\Requests;

use App\Models\ChunkedUpload;
use App\Support\Uploads\SafeSvgValidator;
use App\Support\Uploads\UploadTokenRule;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Validates a company browser-favicon upload (issue #733).
 *
 * Size and type are enforced by the framework rules; the closure adds a
 * content check so a renamed executable or an SVG with active content cannot
 * be stored as a favicon.
 */
class CompanyFaviconRequest extends AuthorizedFormRequest
{
    /** Hard size limit shown in the admin UI, in kilobytes. */
    public const MAX_KB = 512;

    /** Extensions accepted by the file picker. */
    public const ACCEPT = '.png,.ico,.svg,.webp';

    /**
     * Content-detected MIME types accepted for a favicon.
     *
     * @var list<string>
     */
    public const MIME_TYPES = [
        'image/png',
        'image/x-icon',
        'image/vnd.microsoft.icon',
        'image/svg+xml',
        'image/webp',
    ];

    /** Raster icons larger than this on either side are rejected. */
    public const MAX_DIMENSION = 1024;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'favicon_upload_id' => [
                'required',
                'string',
                new UploadTokenRule('company_favicon'),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $error = $this->contentError($value);

                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ],
        ];
    }

    /**
     * Pemeriksaan isi berkas temp (token completed). Dijalankan terhadap berkas
     * yang sudah dirakit, sebelum promosi ke folder permanen.
     */
    private function contentError(string $uploadId): ?string
    {
        $upload = ChunkedUpload::query()->find($uploadId);

        if ($upload === null || ! is_string($upload->stored_path) || $upload->stored_path === '') {
            return __('admin_settings.favicon_invalid_file');
        }

        $mimeType = $upload->mime_type;

        if (! in_array($mimeType, self::MIME_TYPES, true)) {
            return __('admin_settings.favicon_invalid_type');
        }

        try {
            $contents = Storage::disk(config('uploads.disk'))->get($upload->stored_path);
        } catch (Throwable) {
            return __('admin_settings.favicon_invalid_file');
        }

        if ($contents === null) {
            return __('admin_settings.favicon_invalid_file');
        }

        if ($mimeType === 'image/svg+xml') {
            return SafeSvgValidator::isSafe($contents) ? null : __('admin_settings.favicon_active_svg');
        }

        $imageInfo = $this->rasterInfo($contents);

        if ($imageInfo === false) {
            return __('admin_settings.favicon_invalid_content');
        }

        [$width, $height] = $imageInfo;

        if (
            $width < 1
            || $height < 1
            || $width > self::MAX_DIMENSION
            || $height > self::MAX_DIMENSION
        ) {
            return __('admin_settings.favicon_invalid_dimensions');
        }

        return null;
    }

    /**
     * Dimensi raster dibaca dari isi berkas (berlaku untuk disk lokal maupun object storage).
     *
     * @return array{0: int, 1: int}|false
     */
    private function rasterInfo(string $contents): array|false
    {
        $temp = tempnam(sys_get_temp_dir(), 'favicon');

        if ($temp === false) {
            return false;
        }

        try {
            file_put_contents($temp, $contents);

            return @getimagesize($temp) ?: false;
        } finally {
            @unlink($temp);
        }
    }
}
