<?php

namespace App\Http\Requests\Manufacturing;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Manufacturing\Concerns\ScopesQcPayload;
use App\Http\Requests\Manufacturing\Concerns\ValidatesQcQuantities;
use App\Models\QcInspection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi perekaman hasil inspeksi (T6B-PR3, #1334).
 *
 * `status` wajib dan hanya transisi yang diizinkan model yang diterima. Kuantitas
 * efektif (payload bila ada, selain itu nilai tersimpan) wajib memenuhi
 * `passed_qty + failed_qty <= inspected_qty` dengan BCMath.
 */
class RecordQcInspectionRequest extends AuthorizedFormRequest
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
        $quantity = ['sometimes', 'nullable', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'];

        return [
            'status' => ['required', Rule::in(QcInspection::STATUSES)],
            'inspected_qty' => $quantity,
            'passed_qty' => $quantity,
            'failed_qty' => $quantity,
            'results' => ['sometimes', 'nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:2000'],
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
