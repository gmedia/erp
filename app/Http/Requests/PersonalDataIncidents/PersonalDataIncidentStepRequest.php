<?php

namespace App\Http\Requests\PersonalDataIncidents;

use App\Http\Requests\AuthorizedFormRequest;

class PersonalDataIncidentStepRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'assess' => [
                'containment_actions' => ['nullable', 'string', 'max:4000'],
            ],
            'notify' => [
                'authority_notified_at' => ['nullable', 'date', 'before_or_equal:now'],
                'subjects_notified_at' => ['nullable', 'date', 'before_or_equal:now'],
                'notification_reference' => ['nullable', 'string', 'max:191'],
                'containment_actions' => ['nullable', 'string', 'max:4000'],
            ],
            'requestClose' => [
                'closure_notes' => ['required', 'string', 'max:4000'],
            ],
            default => [],
        };
    }
}
