<?php

namespace App\Http\Requests\Reports;

use App\Services\FinancialReportDepartmentFilter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IncomeStatementReportRequest extends FormRequest
{
    public const PRESENTATION_STANDARD = 'standard';

    public const PRESENTATION_PSAK118 = 'psak118';

    /**
     * Aturan department_id: id departemen yang ada, atau 'none' (tanpa departemen).
     * Dipakai juga oleh endpoint GET income-statement lewat ReportController.
     *
     * @return list<mixed>
     */
    public static function departmentIdRules(): array
    {
        return [
            'nullable',
            Rule::anyOf([
                Rule::in([FinancialReportDepartmentFilter::NONE]),
                'integer|exists:departments,id',
            ]),
        ];
    }

    /**
     * Format penyajian; kosong berarti format standar. Dipakai juga oleh endpoint GET income-statement.
     *
     * @return list<mixed>
     */
    public static function presentationRules(): array
    {
        return ['nullable', Rule::in([self::PRESENTATION_STANDARD, self::PRESENTATION_PSAK118])];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'comparison_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id', 'different:fiscal_year_id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'department_id' => self::departmentIdRules(),
            'presentation' => self::presentationRules(),
        ];
    }
}
