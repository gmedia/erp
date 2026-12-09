<?php

namespace App\Http\Requests\Uploads;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadPurposePolicy;
use Closure;
use Illuminate\Validation\Rule;

class InitChunkedUploadRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purpose' => ['required', 'string', 'bail', Rule::in(UploadPurposePolicy::availablePurposes())],
            'file_name' => ['required', 'string', 'max:255', $this->extensionAllowedRule()],
            'file_size' => [
                'required',
                'integer',
                'min:1',
                'max:' . $this->maxBytesForPurpose(),
            ],
        ];
    }

    /**
     * Pesan ukuran dalam MB (bukan kilobyte bawaan Laravel). Sumber batas: max_kb purpose.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file_size.max' => __('upload.file_too_large', ['mb' => $this->maxMegabytesForPurpose()]),
        ];
    }

    /**
     * Ekstensi nama berkas wajib ada di allowlist purpose (tanpa ekstensi, .html, .php, .svg
     * pada purpose non-SVG ditolak). Purpose tidak dikenal ditangani aturan `purpose`.
     */
    private function extensionAllowedRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $purpose = $this->input('purpose');

            if (! is_string($purpose) || ! is_string($value) || ! in_array($purpose, UploadPurposePolicy::availablePurposes(), true)) {
                return;
            }

            if (! UploadPurposePolicy::isExtensionAllowed($purpose, $value)) {
                $fail(__('upload.extension_not_allowed', [
                    'extensions' => implode(', ', UploadPurposePolicy::allowedExtensions($purpose)),
                ]));
            }
        };
    }

    private function maxMegabytesForPurpose(): int
    {
        return max(1, (int) floor($this->maxBytesForPurpose() / 1024 / 1024));
    }

    private function maxBytesForPurpose(): int
    {
        $purpose = (string) $this->input('purpose');
        $maxKb = config('uploads.purposes.' . $purpose . '.max_kb');

        return is_int($maxKb) ? $maxKb * 1024 : 1;
    }
}
