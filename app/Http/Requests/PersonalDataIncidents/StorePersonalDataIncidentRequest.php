<?php

namespace App\Http\Requests\PersonalDataIncidents;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PersonalDataIncident;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class StorePersonalDataIncidentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', StrictPositiveInt::rule(), 'exists:branches,id'],
            'title' => ['required', 'string', 'max:200'],
            'severity' => ['required', 'string', Rule::in(PersonalDataIncident::SEVERITIES)],
            'detected_at' => ['nullable', 'date', 'before_or_equal:now'],
            'affected_data_categories' => ['required', 'array', 'min:1'],
            'affected_data_categories.*' => ['required', 'string', 'distinct', Rule::in(PersonalDataIncident::DATA_CATEGORIES)],
            'estimated_affected_count' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'summary' => ['required', 'string', 'max:4000'],
            'containment_actions' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
