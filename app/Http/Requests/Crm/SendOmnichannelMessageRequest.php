<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi balasan pesan omnichannel (T6C-CRM-PR3, #1454).
 *
 * Lampiran hanya diterima sebagai token chunk upload ber-purpose
 * `omnichannel_attachment`; path/file lokal dari klien selalu ditolak (#1489).
 */
class SendOmnichannelMessageRequest extends AuthorizedFormRequest
{
    public const UPLOAD_PURPOSE = 'omnichannel_attachment';

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(): array
    {
        return [
            'body' => ['required', 'string', 'max:10000'],
            'attachments' => ['sometimes', 'nullable', 'array', 'max:10'],
            'attachments.*' => ['array:upload_id'],
            'attachments.*.path' => ['prohibited'],
            'attachments.*.file' => ['prohibited'],
            'attachments.*.upload_id' => [
                'required',
                'bail',
                'string',
                'size:26',
                'distinct',
                new UploadTokenRule(self::UPLOAD_PURPOSE),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor();
    }
}
