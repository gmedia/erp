<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

/**
 * Asks for the current password before replacing it, so a stolen token alone can't take over the
 * account. Accounts created by social login have none yet and set their first one here.
 */
class ChangePasswordRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'current_password' => [
                'bail',
                Rule::excludeIf(! $this->user()->hasPassword()),
                'required',
                'string',
                'current_password',
            ],
            'password' => ['required', 'string', 'confirmed', 'min:8'],
        ];
    }
}
