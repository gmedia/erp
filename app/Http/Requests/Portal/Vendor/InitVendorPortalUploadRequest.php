<?php

namespace App\Http\Requests\Portal\Vendor;

use App\Actions\Portal\Vendor\SubmitVendorBillAction;
use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadPurposePolicy;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Inisiasi chunk upload portal vendor (T5B-PR4, #1295).
 *
 * Akun portal hanya boleh membuat token untuk purpose lampiran tagihan vendor; purpose lain
 * (logo perusahaan, APK, dokumen internal) ditolak sebelum token dibuat.
 */
class InitVendorPortalUploadRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purpose' => ['required', 'string', Rule::in([SubmitVendorBillAction::ATTACHMENT_PURPOSE])],
            'file_name' => ['required', 'string', 'max:255', $this->extensionAllowedRule()],
            'file_size' => ['required', 'integer', 'min:1', 'max:' . $this->maxBytes()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file_size.max' => __('upload.file_too_large', [
                'mb' => max(1, (int) floor($this->maxBytes() / 1024 / 1024)),
            ]),
            'purpose.in' => __('portal.upload_purpose_invalid'),
        ];
    }

    private function extensionAllowedRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $purpose = SubmitVendorBillAction::ATTACHMENT_PURPOSE;

            if (! UploadPurposePolicy::isExtensionAllowed($purpose, $value)) {
                $fail(__('upload.extension_not_allowed', [
                    'extensions' => implode(', ', UploadPurposePolicy::allowedExtensions($purpose)),
                ]));
            }
        };
    }

    private function maxBytes(): int
    {
        $maxKb = config('uploads.purposes.' . SubmitVendorBillAction::ATTACHMENT_PURPOSE . '.max_kb');

        return is_int($maxKb) ? $maxKb * 1024 : 1;
    }
}
