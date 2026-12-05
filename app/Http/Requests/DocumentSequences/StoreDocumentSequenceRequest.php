<?php

namespace App\Http\Requests\DocumentSequences;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\DocumentSequence;
use App\Support\DocumentSequences\SeqPlaceholderRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreDocumentSequenceRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'document_type' => ['required', 'string', 'max:64'],
            'prefix' => ['required', 'string', 'max:32'],
            'format_pattern' => ['nullable', 'string', 'max:100', new SeqPlaceholderRule],
            'reset_policy' => ['required', 'string', Rule::in(['yearly', 'monthly', 'never'])],
            'padding' => ['nullable', 'integer', 'min:1', 'max:12'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Index unik tidak menegakkan keunikan saat branch_id NULL (MariaDB),
     * sehingga duplikat definisi global dicek di aplikasi.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $companyId = $this->input('company_id') ?? DocumentSequence::DEFAULT_COMPANY_ID;

                $exists = DocumentSequence::query()
                    ->where('company_id', $companyId)
                    ->where('document_type', $this->input('document_type'))
                    ->where('period_key', DocumentSequence::PERIOD_ALL)
                    ->when(
                        $this->filled('branch_id'),
                        fn ($query) => $query->where('branch_id', $this->input('branch_id')),
                        fn ($query) => $query->whereNull('branch_id'),
                    )
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('document_type', __('document_sequences.duplicate_definition'));
                }
            },
        ];
    }
}
