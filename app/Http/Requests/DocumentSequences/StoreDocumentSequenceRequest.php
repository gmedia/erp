<?php

namespace App\Http\Requests\DocumentSequences;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\DocumentSequence;
use App\Support\Access\BranchScopeResolver;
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
     * Indeks unik `doc_seq_number_unique` memakai kolom generated `branch_scope_key`
     * (COALESCE(branch_id, 0)), sehingga duplikat definisi global sudah ditegakkan DB.
     * Pengecekan di aplikasi tetap dilakukan agar pesan 422 ramah pengguna.
     *
     * Operator ber-cabang yang meminta cabang lain dilewati di sini (lihat langkah 1 di bawah),
     * agar respons selalu 403 dari controller dan tidak membocorkan keberadaan definisi lintas cabang.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                // 1) Skop cabang: cabang target harus sama dengan cabang operator, sebelum query duplikat.
                $scopedBranchId = app(BranchScopeResolver::class)->resolve($this->user(), null);
                $targetBranchId = $this->filled('branch_id') && is_numeric($this->input('branch_id'))
                    ? (int) $this->input('branch_id')
                    : null;

                if ($scopedBranchId !== null && $targetBranchId !== $scopedBranchId) {
                    return;
                }

                // 2) Cek duplikat di cabang target (atau global) untuk pesan 422.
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
