<?php

namespace App\Http\Requests\PostDatedCheck;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi penolakan / bounce giro (T7B1-PR4, #1585).
 */
class BouncePostDatedCheckRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'bounced_date' => ['required', 'date'],
            'bounce_reason' => ['required', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('bounce_reason');

        if (is_string($reason)) {
            $this->merge(['bounce_reason' => trim($reason)]);
        }
    }
}
