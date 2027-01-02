<?php

namespace App\Http\Requests\RecurringDocuments;

use App\Http\Requests\BaseListingRequest;
use App\Models\RecurringDocument;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class IndexRecurringDocumentRequest extends BaseListingRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->searchRules(),
            'document_type' => ['nullable', 'string', Rule::in(RecurringDocument::DOCUMENT_TYPES)],
            'status' => ['nullable', 'string', Rule::in(RecurringDocument::STATUSES)],
            'frequency' => ['nullable', 'string', Rule::in(RecurringDocument::FREQUENCIES)],
            'branch_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            ...$this->paginationRules(),
        ];
    }
}
