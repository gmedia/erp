<?php

namespace App\Http\Requests\Hr;

use App\Models\WorkShift;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateWorkShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Pasangan jam diverifikasi dari hasil merge dengan record (partial PUT), bukan hanya input.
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

                /** @var WorkShift|null $shift */
                $shift = $this->route('work_shift');

                $start = $this->input('start_time', $shift ? substr((string) $shift->start_time, 0, 5) : null);
                $end = $this->input('end_time', $shift ? substr((string) $shift->end_time, 0, 5) : null);

                if (! is_string($start) || ! is_string($end)) {
                    return;
                }

                if ($start === $end) {
                    $validator->errors()->add('end_time', __('hr.work_shift_end_equals_start'));

                    return;
                }

                // is_overnight tidak dikirim -> controller menurunkannya dari pasangan merge; tidak dicocokkan dengan nilai lama.
                if ($this->has('is_overnight')) {
                    $isOvernight = $this->input('is_overnight');

                    if ($isOvernight !== null && (bool) $isOvernight !== ($start > $end)) {
                        $validator->errors()->add('is_overnight', __('hr.work_shift_overnight_mismatch'));
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var WorkShift|null $shift */
        $shift = $this->route('work_shift');

        return [
            'code' => ['sometimes', 'required', 'bail', 'string', 'max:32', Rule::unique('work_shifts', 'code')->ignore($shift?->id)],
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
