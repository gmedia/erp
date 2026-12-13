<?php

namespace App\Http\Requests\ShiftScheduling;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Pengali lembur baru (T6D-PR5, #1395). Pengali minimal 1 dan maksimal 9.9999 (4 desimal, sesuai kolom).
 */
class StoreOvertimeRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'work_shift_id' => ['nullable', 'integer', 'bail', Rule::exists('work_shifts', 'id')->where(fn ($q) => $q->where('is_active', true))],
            'weekday_multiplier' => ['required', 'numeric', 'min:1', 'max:9.9999'],
            'weekend_multiplier' => ['required', 'numeric', 'min:1', 'max:9.9999'],
            'holiday_multiplier' => ['required', 'numeric', 'min:1', 'max:9.9999'],
            'min_minutes' => ['nullable', 'integer', 'min:0', 'max:720'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
