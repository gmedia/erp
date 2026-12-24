<?php

namespace App\Http\Requests\TwoFactor;

use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;

/**
 * Asks for the password again before showing a 2FA secret or weakening 2FA, so a stolen token alone
 * can't do either.
 */
class PasswordProtectedTwoFactorRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $password = $this->user()?->password;

        if (! is_string($password) || $password === '') {
            throw ApiErrorException::translated(422, 'two_factor.password_required', 'two_factor.password_required');
        }
    }
}
