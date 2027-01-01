<?php

namespace App\Http\Requests\Reports;

use App\Domain\Company\CompanyScopeResolver;
use App\Services\FinancialReportDepartmentFilter;
use App\Support\Company\CompanyQueryScope;
use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

class ProfitLossByDepartmentReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'department_ids' => ['nullable', 'array'],
            'department_ids.*' => ['required', $this->departmentColumnRule()],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $departmentIds = $this->input('department_ids');

            if (! is_array($departmentIds) || $departmentIds === []) {
                return;
            }

            $numericByKey = [];

            foreach ($departmentIds as $key => $value) {
                if ($value === FinancialReportDepartmentFilter::NONE) {
                    continue;
                }

                $id = StrictPositiveInt::coerce($value);

                if ($id !== null) {
                    $numericByKey[$key] = $id;
                }
            }

            if ($numericByKey === []) {
                return;
            }

            $companyId = app(CompanyScopeResolver::class)->resolve($this);

            $allowedIds = DB::table('journal_entry_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
                ->join('departments', 'departments.id', '=', 'journal_entry_lines.department_id')
                ->whereIn('journal_entry_lines.department_id', array_values(array_unique($numericByKey)))
                ->where('journal_entries.status', 'posted')
                ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'journal_entries.company_id', $companyId))
                ->distinct()
                ->pluck('journal_entry_lines.department_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            foreach ($numericByKey as $key => $id) {
                if (! in_array($id, $allowedIds, true)) {
                    $validator->errors()->add(
                        "department_ids.{$key}",
                        (string) __('financial_reports.department_invalid'),
                    );
                }
            }
        }];
    }

    private function departmentColumnRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === FinancialReportDepartmentFilter::NONE) {
                return;
            }

            $valid = (is_int($value) && $value > 0)
                || (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1);

            if (! $valid) {
                $fail('validation.integer')->translate(['attribute' => str_replace('_', ' ', $attribute)]);
            }
        };
    }
}
