<?php

namespace App\Http\Requests\DocumentSequences;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\DocumentSequences\SeqPlaceholderRule;
use Illuminate\Validation\Rule;

class UpdateDocumentSequenceRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'prefix' => ['sometimes', 'required', 'string', 'max:32'],
            'format_pattern' => ['sometimes', 'required', 'string', 'max:100', new SeqPlaceholderRule],
            'reset_policy' => ['sometimes', 'required', 'string', Rule::in(['yearly', 'monthly', 'never'])],
            'padding' => ['sometimes', 'required', 'integer', 'min:1', 'max:12'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
