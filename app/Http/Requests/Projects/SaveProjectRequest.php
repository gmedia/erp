<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Project;
use App\Support\Projects\ProjectRuleSet;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Validation\Rule;

/**
 * Validasi store & update proyek (T4C-PR1, #1073). Dipanggil dari controller SETELAH cakupan cabang
 * diperiksa (anti-oracle 422 lintas cabang). `branch_id` hanya diterima saat store (saat update wajib tidak dikirim: `missing`).
 * `$branchId` = cabang proyek tujuan; membatasi `customer_id` & `sales_order_id`.
 */
class SaveProjectRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate, ?int $branchId = null): array
    {
        $required = $isCreate ? ['bail', 'required'] : ['bail', 'sometimes', 'required'];
        $optionalFk = fn (string $table): array => ['bail', 'sometimes', 'nullable', 'integer:strict', 'min:1', 'exists:' . $table . ',id'];
        // Pelanggan & sales order wajib berada di cabang proyek (anti-IDOR lintas cabang).
        $branchScopedFk = fn (string $table): array => ['bail', 'sometimes', 'nullable', 'integer:strict', 'min:1', Rule::exists($table, 'id')->where('branch_id', $branchId)];

        return [
            'branch_id' => $isCreate ? ['bail', 'required', 'integer:strict', 'min:1', 'exists:branches,id'] : ['missing'],
            'name' => [...$required, 'string', 'max:160'],
            'description' => ['bail', 'sometimes', 'nullable', 'string', 'max:5000'],
            'billing_type' => [...$required, 'string', Rule::in(Project::BILLING_TYPES)],
            'status' => ['bail', 'sometimes', 'nullable', 'string', Rule::in(Project::STATUSES)],
            'department_id' => $optionalFk('departments'),
            'customer_id' => $branchScopedFk('customers'),
            'sales_order_id' => $branchScopedFk('sales_orders'),
            'project_manager_id' => $optionalFk('employees'),
            'currency_id' => $optionalFk('currencies'),
            'contract_value' => ProjectRuleSet::money(false),
            'budget_amount' => ProjectRuleSet::money(false),
            'start_date' => ProjectRuleSet::date(false),
            'target_end_date' => ProjectRuleSet::date(false),
            'actual_end_date' => ProjectRuleSet::date(false),
            'attachment_upload_id' => ['bail', 'sometimes', 'nullable', 'string', 'size:26', new UploadTokenRule('project_attachment')],
        ];
    }
}
