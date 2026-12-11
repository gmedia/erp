<?php

namespace App\Http\Requests\Portal;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi login portal eksternal (T5B-PR1, #1292): perusahaan via `company_code` atau `company_id`.
 */
class PortalLoginRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_code' => ['nullable', 'string', 'max:30', 'required_without:company_id'],
            'company_id' => ['nullable', 'integer', 'min:1', 'required_without:company_code'],
            'email' => ['required', 'string', 'email', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }
}
