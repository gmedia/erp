<?php

namespace App\Http\Requests\TwoFactor;

use App\Exceptions\ApiErrorException;
use Illuminate\Contracts\Validation\Validator;

/**
 * The administrator's own password, answered with an error code like the other refusals of this endpoint.
 */
class ResetUserTwoFactorRequest extends PasswordProtectedTwoFactorRequest
{
    protected function failedValidation(Validator $validator): never
    {
        throw ApiErrorException::translated(422, 'two_factor.password_invalid', 'two_factor.password_invalid');
    }
}
