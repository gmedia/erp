<?php

namespace App\Http\Requests\Hr;

use App\Models\WorkShift;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWorkShiftRequest extends FormRequest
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
        /** @var WorkShift|null $shift */
        $shift = $this->route('work_shift');

        return [
            'code' => ['sometimes', 'required', 'string', 'max:32', Rule::unique('work_shifts', 'code')->ignore($shift?->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'start_time' => ['sometimes', 'required', 'date_format:H:i'],
            'end_time' => ['sometimes', 'required', 'date_format:H:i'],
            'break_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:480'],
            'late_grace_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:240'],
            'early_leave_grace_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:240'],
            'is_overnight' => ['sometimes', 'nullable', 'boolean'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
        ];
    }
}
