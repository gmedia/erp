<?php

namespace App\Http\Requests\BlanketAgreements;

use App\Http\Requests\AuthorizedFormRequest;

class CloseBlanketAgreementRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['bail', 'required', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('reason') && $this->has('close_reason')) {
            $this->merge(['reason' => $this->input('close_reason')]);
        }
    }
}
