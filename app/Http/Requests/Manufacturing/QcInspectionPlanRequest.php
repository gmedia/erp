<?php

namespace App\Http\Requests\Manufacturing;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Manufacturing\Concerns\ScopesQcPayload;
use App\Models\QcInspectionPlan;
use Illuminate\Validation\Rule;

/**
 * Validasi CRUD rencana inspeksi mutu (T6B-PR3, #1334).
 *
 * Record route-bound milik perusahaan/cabang lain ditolak 404 di `authorize()`
 * SEBELUM aturan validasi berjalan (anti-IDOR), sehingga payload tidak valid pun
 * tidak membocorkan keberadaan record.
 */
class QcInspectionPlanRequest extends AuthorizedFormRequest
{
    use ScopesQcPayload;

    public function authorize(): bool
    {
        $plan = $this->route('qcInspectionPlan');

        if ($plan instanceof QcInspectionPlan) {
            $this->assertBranchAccessible($plan->branch_id);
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
                // Filter GET tidak memakai `exists:` lintas tenant (anti existence-oracle).
                'branch_id' => ['nullable', 'integer', 'min:1'],
                'product_id' => ['nullable', 'integer', 'min:1'],
                'product_category_id' => ['nullable', 'integer', 'min:1'],
                'stage' => ['nullable', Rule::in(QcInspectionPlan::STAGES)],
                'is_active' => ['nullable', 'boolean'],
                'search' => ['nullable', 'string', 'max:255'],
                'page' => ['nullable', 'integer', 'min:1'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            ];
        }

        $required = $this->isMethod('put') || $this->isMethod('patch') ? 'sometimes' : 'required';

        return [
            'branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'code' => [$required, 'string', 'max:40'],
            'name' => [$required, 'string', 'max:150'],
            'stage' => [$required, Rule::in(QcInspectionPlan::STAGES)],
            'product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'product_category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'criteria' => [$this->isMethod('put') || $this->isMethod('patch') ? 'sometimes' : 'present', 'array'],
            'criteria.*.label' => ['sometimes', 'string', 'max:150'],
            'criteria.*.required' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // Kepemilikan perusahaan selalu diturunkan dari konteks request, bukan payload klien.
            'company_id' => ['prohibited'],
        ];
    }
}
