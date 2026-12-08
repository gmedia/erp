<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Project;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Validation\Rule;

/**
 * Validasi filter laporan profitabilitas proyek (T4C-PR6, #1120). Dipakai daftar dan ekspor.
 * Semua aturan diawali `bail`; `branch_id` sengaja tidak diverifikasi `exists` agar cakupan cabang
 * (403) diputuskan resolver, bukan oracle validasi.
 */
class ProjectProfitabilityReportRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['bail', 'nullable', 'string', 'max:255'],
            'status' => ['bail', 'nullable', 'string', Rule::in(Project::STATUSES)],
            'customer_id' => ['bail', 'nullable', 'integer:strict', 'min:1'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'date_from' => ProjectRuleSet::date(),
            'date_to' => ProjectRuleSet::date(),
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['bail', 'nullable', 'integer', 'min:1'],
            'format' => ['bail', 'nullable', 'string', Rule::in(['xlsx', 'csv'])],
        ];
    }
}
