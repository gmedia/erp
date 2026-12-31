<?php

namespace App\Http\Requests\PersonalDataRequests;

use App\Http\Requests\BaseListingRequest;
use App\Models\PersonalDataRequest;
use App\Support\Privacy\PersonalDataMap;
use Illuminate\Validation\Rule;

class IndexPersonalDataRequestRequest extends BaseListingRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->searchRules(),
            'type' => ['nullable', 'string', Rule::in(PersonalDataRequest::TYPES)],
            'status' => ['nullable', 'string', Rule::in(PersonalDataRequest::STATUSES)],
            'subject_type' => ['nullable', 'string', Rule::in(array_keys(PersonalDataMap::SUBJECTS))],
            'deadline' => ['nullable', 'string', Rule::in(['overdue', 'due_soon'])],
            ...$this->paginationRules(),
        ];
    }
}
