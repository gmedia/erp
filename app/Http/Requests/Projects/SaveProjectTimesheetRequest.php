<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi store & update timesheet proyek (T4C-PR2, #1083).
 *
 * Aturan lintas-baris (Senin, rentang minggu, total harian <= 24 jam, kepemilikan proyek/tugas,
 * cakupan cabang/perusahaan) diperiksa SaveProjectTimesheetAction setelah validasi dasar lulus.
 * Jalur self-service tidak pernah menerima `employee_id`: identitas diturunkan dari user login.
 */
class SaveProjectTimesheetRequest extends AuthorizedFormRequest
{
    public const HOURS_REGEX = 'regex:/\A\d{1,2}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate, bool $withEmployee = true): array
    {
        $required = $isCreate ? ['bail', 'required'] : ['bail', 'sometimes', 'required'];

        $rules = [
            'week_start_date' => [...$required, 'string', 'date_format:Y-m-d'],
            'notes' => ['bail', 'sometimes', 'nullable', 'string', 'max:2000'],
            'strict_attendance' => ['bail', 'sometimes', 'nullable', 'boolean'],
            'entries' => [...$required, 'array', 'min:1', 'max:200'],
            'entries.*' => ['bail', 'array'],
            'entries.*.project_id' => ['bail', 'required', 'integer:strict', 'min:1'],
            'entries.*.project_task_id' => ['bail', 'nullable', 'integer:strict', 'min:1'],
            'entries.*.work_date' => ['bail', 'required', 'string', 'date_format:Y-m-d'],
            'entries.*.hours' => ['bail', 'required', 'numeric', self::HOURS_REGEX],
            'entries.*.is_billable' => ['bail', 'sometimes', 'nullable', 'boolean'],
            'entries.*.description' => ['bail', 'sometimes', 'nullable', 'string', 'max:2000'],
        ];

        if ($withEmployee) {
            $rules['employee_id'] = $isCreate
                ? ['bail', 'required', 'integer:strict', 'min:1', 'exists:employees,id']
                : ['missing'];
        }

        return $rules;
    }
}
