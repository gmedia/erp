<?php

namespace App\Http\Requests\Hr;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreWorkShiftRequest extends FormRequest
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
            'code' => ['bail', 'required', 'string', 'max:32', 'unique:work_shifts,code'],
            'name' => ['required', 'string', 'max:120'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
            'late_grace_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'early_leave_grace_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'is_overnight' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Pasangan jam hasil input diverifikasi di sini (start != end, dan is_overnight konsisten dengan urutan jam).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $start = $this->input('start_time');
                $end = $this->input('end_time');
                $isOvernight = $this->input('is_overnight');

                if ($start === $end) {
                    $validator->errors()->add('end_time', __('hr.work_shift_end_equals_start'));

                    return;
                }

                if ($isOvernight !== null && (bool) $isOvernight !== ($start > $end)) {
                    $validator->errors()->add('is_overnight', __('hr.work_shift_overnight_mismatch'));
                }
            },
        ];
    }
}
