<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi pengajuan lembur (store & update, T3A-PR3b #1044).
 *
 * Durasi, multiplier, dan day_type diturunkan di server (OvertimeMultiplierCalculator);
 * nilai klien untuk field turunan diabaikan.
 */
class OvertimeRequestRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return OvertimeScheduleRules::rules() + [
            'employee_id' => ['bail', 'required', 'integer', 'exists:employees,id'],
            'branch_id' => ['bail', 'required', 'integer', 'exists:branches,id'],
            'company_id' => ['bail', 'nullable', 'integer', 'exists:companies,id'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
