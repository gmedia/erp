<?php

namespace App\Http\Requests\PersonalDataIncidents;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PersonalDataIncident;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class UpdatePersonalDataIncidentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['sometimes', 'nullable', StrictPositiveInt::rule(), 'exists:branches,id'],
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'severity' => ['sometimes', 'required', 'string', Rule::in(PersonalDataIncident::SEVERITIES)],
            'affected_data_categories' => ['sometimes', 'required', 'array', 'min:1'],
            'affected_data_categories.*' => ['required', 'string', 'distinct', Rule::in(PersonalDataIncident::DATA_CATEGORIES)],
            'estimated_affected_count' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'summary' => ['sometimes', 'required', 'string', 'max:4000'],
            'containment_actions' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ];
    }
}
