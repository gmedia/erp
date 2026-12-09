<?php

namespace App\Http\Requests\Hr;

use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Hr\Concerns\StrictIntegerRule;
use App\Http\Requests\Hr\Concerns\ValidatesEffectiveRange;
use App\Models\EmployeeSalaryComponent;
use Illuminate\Validation\Validator;

/**
 * Validasi nilai komponen gaji per karyawan (T3A-PR4, #1037).
 *
 * Satu karyawan tidak boleh memiliki dua nilai untuk komponen yang sama dengan rentang tumpang tindih.
 */
class EmployeeSalaryComponentRequest extends AuthorizedFormRequest
{
    use EnforcesEmployeeScope;
    use ValidatesEffectiveRange;

    /**
     * Isolasi tenant (#1178) SEBELUM validasi (anti-oracle 422): karyawan record saat ini dan karyawan
     * target payload wajib berada di perusahaan aktif dan cabang yang diizinkan, selain itu 404.
     */
    public function authorize(): bool
    {
        $current = $this->route('employeeSalaryComponent');

        if ($current instanceof EmployeeSalaryComponent) {
            $this->abortUnlessEmployeeInTenantScope($this, $current->employee_id);
        }

        if ($this->has('employee_id')) {
            $this->abortUnlessEmployeeInTenantScope($this, $this->input('employee_id'));
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'employee_id' => [$required, 'bail', StrictIntegerRule::positive(), 'exists:employees,id'],
            'payroll_component_id' => [$required, 'integer', 'exists:payroll_components,id'],
            'amount' => [$required, 'numeric', 'min:0', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'effective_from' => [$required, 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        /** @var EmployeeSalaryComponent|null $current */
        $current = $this->route('employeeSalaryComponent');
        $employeeId = $this->exists('employee_id') ? $this->input('employee_id') : $current?->employee_id;
        $componentId = $this->exists('payroll_component_id') ? $this->input('payroll_component_id') : $current?->payroll_component_id;

        return [
            $this->effectiveRangeRule(
                EmployeeSalaryComponent::class,
                ['employee_id' => $employeeId, 'payroll_component_id' => $componentId],
                $current,
            ),
        ];
    }
}
