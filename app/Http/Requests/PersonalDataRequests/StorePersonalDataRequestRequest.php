<?php

namespace App\Http\Requests\PersonalDataRequests;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PersonalDataRequest;
use App\Support\Privacy\PersonalDataMap;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class StorePersonalDataRequestRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(PersonalDataRequest::TYPES)],
            'subject_type' => ['required', 'string', Rule::in(array_keys(PersonalDataMap::SUBJECTS))],
            // Tanpa `exists`: subjek dicari di perusahaan aktif, dengan jawaban yang sama untuk id asing dan id kosong.
            'subject_id' => ['bail', 'required', StrictPositiveInt::rule()],
            'requester_relation' => ['required', 'string', Rule::in(PersonalDataRequest::REQUESTER_RELATIONS)],
            'requester_name' => ['required', 'string', 'max:150'],
            'requester_contact' => ['required', 'string', 'max:191'],
            'received_at' => ['nullable', 'date', 'before_or_equal:now'],
            'description' => ['nullable', 'required_if:type,' . PersonalDataRequest::TYPE_CORRECTION, 'string', 'max:2000'],
        ];
    }
}
