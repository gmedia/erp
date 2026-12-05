<?php

namespace App\Http\Requests\DocumentSequences;

use App\Http\Requests\AuthorizedFormRequest;

class PreviewDocumentNumberRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'document_type' => ['required', 'string', 'max:64'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'date' => ['nullable', 'date'],
        ];
    }
}
