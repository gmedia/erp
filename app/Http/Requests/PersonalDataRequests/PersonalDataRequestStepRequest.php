<?php

namespace App\Http\Requests\PersonalDataRequests;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Isian satu langkah proses; aturannya mengikuti langkah di URL.
 */
class PersonalDataRequestStepRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'verify' => ['verification_note' => ['required', 'string', 'min:5', 'max:500']],
            'reject' => ['rejection_reason' => ['required', 'string', 'min:5', 'max:1000']],
            'complete' => ['completion_note' => ['nullable', 'string', 'max:2000']],
            'approve' => ['documents_archived' => ['nullable', 'boolean']],
            'notify' => ['notified_at' => ['required', 'date', 'before_or_equal:now']],
            default => [],
        };
    }
}
