<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

abstract class AbstractEmployeeRequest extends AuthorizedFormRequest
{
    use HasSometimesArrayRules;
    use ValidatesCustomFields;

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'employee_id' => $this->withSometimes(['required', 'string', $this->employeeIdUniqueRule()]),
            'name' => $this->withSometimes(['required', 'string', 'max:255']),
            'email' => $this->withSometimes(['required', 'email', $this->emailUniqueRule()]),
            'phone' => 'nullable|string|max:20',
            'current_employment.department_id' => $this->withSometimes(['required', 'exists:departments,id']),
            'current_employment.position_id' => $this->withSometimes(['required', 'exists:positions,id']),
            'current_employment.branch_id' => $this->withSometimes(['required', 'exists:branches,id']),
            'current_employment.company_id' => $this->withSometimes(['required', 'exists:companies,id']),
            'current_employment.salary' => 'nullable|numeric|min:0',
            'current_employment.hire_date' => $this->withSometimes(['required', 'date']),
            'current_employment.employment_status' => $this->withSometimes(['required', 'string', 'in:regular,intern']),
            'current_employment.termination_date' => 'nullable|date',
            ...$this->customFieldRules(),
        ];
    }

    protected function customFieldEntity(): string
    {
        return 'employees';
    }

    abstract protected function usesSometimes(): bool;

    private function employeeIdUniqueRule(): string|Unique
    {
        if (! $this->usesSometimes()) {
            return 'unique:employees,employee_id';
        }

        return Rule::unique('employees', 'employee_id')->ignore($this->route('employee')->id);
    }

    private function emailUniqueRule(): string|Unique
    {
        if (! $this->usesSometimes()) {
            return 'unique:employees,email';
        }

        return Rule::unique('employees', 'email')->ignore($this->route('employee')->id);
    }
}
