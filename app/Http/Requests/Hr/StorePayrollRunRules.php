<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\Hr\Concerns\StrictIntegerRule;
use App\Models\PayrollRun;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Validator;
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
            'holiday_date' => ['bail', 'nullable', 'prohibited_unless:run_type,' . PayrollRun::TYPE_THR, 'date_format:Y-m-d'],
            'notes' => ['bail', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * THR dibayar paling lambat 7 hari sebelum hari raya, jadi hari rayanya jatuh di bulan run atau bulan berikutnya.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(array $input): array
    {
        $validator = Validator::make($input, self::rules());

        $validator->after(function (ValidatorContract $validator) use ($input): void {
            if ($validator->errors()->isNotEmpty() || empty($input['holiday_date'])) {
                return;
            }

            $start = CarbonImmutable::create((int) $input['period_year'], (int) $input['period_month'], 1)->startOfDay();
            $holiday = CarbonImmutable::parse((string) $input['holiday_date'])->startOfDay();

            if ($holiday->lessThan($start) || $holiday->greaterThan($start->addMonth()->endOfMonth())) {
                $validator->errors()->add('holiday_date', __('hr.payroll_run_holiday_date_range'));
            }
        });

        return $validator->validate();
    }
}
