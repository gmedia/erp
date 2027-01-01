<?php

namespace App\Http\Requests\PersonalDataIncidents;

use App\Http\Requests\BaseListingRequest;
use App\Models\PersonalDataIncident;
use Illuminate\Validation\Rule;

class IndexPersonalDataIncidentRequest extends BaseListingRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->searchRules(),
            'severity' => ['nullable', 'string', Rule::in(PersonalDataIncident::SEVERITIES)],
            'status' => ['nullable', 'string', Rule::in(PersonalDataIncident::STATUSES)],
            'deadline' => ['nullable', 'string', Rule::in(PersonalDataIncident::DEADLINE_STATES)],
            ...$this->paginationRules(),
        ];
    }
}
