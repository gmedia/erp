<?php

namespace App\Http\Requests\PersonalDataRequests;

use App\Http\Requests\BaseListingRequest;
use App\Support\Privacy\PersonalDataMap;
use Illuminate\Validation\Rule;

class IndexPersonalDataSubjectRequest extends BaseListingRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'subject_type' => ['required', 'string', Rule::in(array_keys(PersonalDataMap::SUBJECTS))],
            ...$this->searchRules(),
        ];
    }
}
