<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Validation\Rule;

/**
 * Validasi penagihan proyek (T4C-PR3b, #1113). Semua aturan diawali `bail`; id berasal dari array integer ketat.
 */
class BillProjectRequest extends AuthorizedFormRequest
{
    /**
     * `tax_group_id` dibatasi ke grup pajak aktif milik perusahaan proyek (atau global); grup lain/nonaktif
     * -> 422 seragam sehingga tidak ada oracle keberadaan lintas perusahaan.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(?int $companyId): array
    {
        return [
            'invoice_date' => ProjectRuleSet::date(),
            'date_from' => ProjectRuleSet::date(),
            'date_to' => ProjectRuleSet::date(),
            'tax_group_id' => [
                'bail', 'sometimes', 'nullable', 'integer:strict', 'min:1',
                Rule::exists('tax_groups', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->where(fn ($scope) => $scope->whereNull('company_id')->orWhere('company_id', $companyId))),
            ],
            'entry_ids' => ['bail', 'sometimes', 'nullable', 'array', 'min:1', 'max:500'],
            'entry_ids.*' => ['bail', 'integer:strict', 'min:1'],
            'milestone_ids' => ['bail', 'sometimes', 'nullable', 'array', 'min:1', 'max:100'],
            'milestone_ids.*' => ['bail', 'integer:strict', 'min:1'],
            'notes' => ['bail', 'sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
