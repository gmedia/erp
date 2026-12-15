<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi balasan pesan omnichannel (T6C-CRM-PR3, #1454).
 */
class SendOmnichannelMessageRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(): array
    {
        return [
            'body' => ['required', 'string', 'max:10000'],
            'attachments' => ['sometimes', 'nullable', 'array'],
            'attachments.*' => ['array'],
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
