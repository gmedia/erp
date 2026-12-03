<?php

namespace App\Http\Requests\MobileAppReleases;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

class StoreMobileAppReleaseRequest extends AuthorizedFormRequest
{
    /**
     * APK dikirim sebagai token chunk upload (#836, U3), bukan berkas multipart.
     * Token dipindah ke folder permanen di dalam transaksi rilis
     * (lihat StoreMobileAppReleaseAction).
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'apk_upload_id' => ['required', 'string', new UploadTokenRule('mobile_app_release_apk')],
            'version_name' => ['required', 'string', 'max:50'],
            'version_code' => ['required', 'integer', 'min:1', 'unique:mobile_app_releases,version_code'],
            'min_supported_version_code' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'apk_upload_id' => 'APK file',
            'version_code' => 'version code',
            'min_supported_version_code' => 'minimum supported version code',
        ];
    }
}
