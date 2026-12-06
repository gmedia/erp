<?php

namespace App\Http\Requests\Tax;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Parameter Laporan Rekonsiliasi SPT Masa. Cabang dipaksa ke scope caller di controller.
 */
class IndexTaxReconciliationReportRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'tax_period_year' => ['required', 'integer', 'between:2000,2100'],
            'tax_period_month' => ['required', 'integer', 'between:1,12'],
        ];
    }
}
