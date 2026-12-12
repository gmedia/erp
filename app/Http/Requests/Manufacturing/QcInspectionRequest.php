<?php

namespace App\Http\Requests\Manufacturing;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Manufacturing\Concerns\ScopesQcPayload;
use App\Http\Requests\Manufacturing\Concerns\ValidatesQcQuantities;
use App\Models\QcInspection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi CRUD catatan inspeksi mutu (T6B-PR3, #1334).
 *
 * Status hanya diubah lewat endpoint `record` (transisi eksplisit); field status pada
 * payload tulis ditolak `prohibited`. Invariant `passed + failed <= inspected` ditegakkan
 * dengan BCMath di `after()` memakai nilai efektif (payload bila ada, selain itu nilai tersimpan)
 * sehingga PUT parsial tidak bisa menghasilkan kombinasi qty yang mustahil.
 */
class QcInspectionRequest extends AuthorizedFormRequest
{
    use ScopesQcPayload;
    use ValidatesQcQuantities;

    public function authorize(): bool
    {
        $inspection = $this->route('qcInspection');

        if ($inspection instanceof QcInspection) {
            $this->assertBranchAccessible($inspection->branch_id);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return [
                // Filter GET tanpa `exists:` lintas tenant: query di-scope perusahaan/cabang.
                'branch_id' => ['nullable', 'integer', 'min:1'],
                'qc_inspection_plan_id' => ['nullable', 'integer', 'min:1'],
                'product_id' => ['nullable', 'integer', 'min:1'],
                'product_lot_id' => ['nullable', 'integer', 'min:1'],
                'source_type' => ['nullable', Rule::in(QcInspection::SOURCE_TYPES)],
                'status' => ['nullable', Rule::in(QcInspection::STATUSES)],
                'search' => ['nullable', 'string', 'max:255'],
                'page' => ['nullable', 'integer', 'min:1'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            ];
        }

        $required = $this->isMethod('put') || $this->isMethod('patch') ? 'sometimes' : 'required';
        $quantity = ['sometimes', 'nullable', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'];

        return [
            'branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'qc_inspection_plan_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'inspection_number' => [$required, 'string', 'max:40'],
            'source_type' => [$required, Rule::in(QcInspection::SOURCE_TYPES)],
            'source_id' => [$required, 'integer', 'min:1'],
            'product_id' => [$required, 'integer', 'min:1'],
            'product_lot_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'inspected_qty' => $quantity,
            'passed_qty' => $quantity,
            'failed_qty' => $quantity,
            'results' => ['sometimes', 'nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // Status & kepemilikan perusahaan tidak boleh disuntik dari klien.
            'status' => ['prohibited'],
            'company_id' => ['prohibited'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $this->assertQuantityInvariant($validator);
        }];
    }
}
