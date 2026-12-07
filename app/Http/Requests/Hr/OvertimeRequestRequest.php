<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\OvertimeRateConfig;
use Illuminate\Validation\Rule;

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
        return [
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'overtime_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'is_overnight' => ['sometimes', 'boolean'],
            'day_type' => ['required', 'string', Rule::in(OvertimeRateConfig::DAY_TYPES)],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
