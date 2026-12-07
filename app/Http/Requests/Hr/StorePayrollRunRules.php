<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\Hr\Concerns\StrictIntegerRule;
use App\Models\PayrollRun;
use Illuminate\Validation\Rule;

/**
 * Aturan validasi pembuatan payroll run (T3A-PR5a, #1055).
 *
 * Dipakai lewat `Validator::make` di controller agar cakupan cabang dicek SEBELUM validasi
 * (tidak menjadi oracle lintas cabang). `bail` selalu di indeks 0.
 */
final class StorePayrollRunRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'branch_id' => ['bail', 'required', StrictIntegerRule::positive(), 'exists:branches,id'],
            'company_id' => ['bail', 'nullable', StrictIntegerRule::positive(), 'exists:companies,id'],
            'period_year' => ['bail', 'required', StrictIntegerRule::positive(), 'integer', 'between:2000,2100'],
            'period_month' => ['bail', 'required', StrictIntegerRule::positive(), 'integer', 'between:1,12'],
            'run_type' => ['bail', 'required', 'string', Rule::in(PayrollRun::RUN_TYPES)],
            'notes' => ['bail', 'nullable', 'string', 'max:2000'],
        ];
    }
}
