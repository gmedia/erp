<?php

namespace App\Http\Requests\TwoFactor;

use App\Http\Requests\AuthorizedFormRequest;

class ConfirmTwoFactorSetupRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'digits:6'],
        ];
    }
}
