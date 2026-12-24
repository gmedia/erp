<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\AuthorizedFormRequest;

class VerifyLoginTwoFactorRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'ticket' => ['required', 'string', 'max:128'],
            'code' => ['nullable', 'required_without:recovery_code', 'string', 'digits:6'],
            'recovery_code' => ['nullable', 'required_without:code', 'prohibits:code', 'string', 'max:64'],
        ];
    }
}
