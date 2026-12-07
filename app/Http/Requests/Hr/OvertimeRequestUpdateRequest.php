<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi ubah jadwal pengajuan lembur draft (T3A-PR3b #1044).
 *
 * employee_id dan branch_id TIDAK dapat diubah lewat jalur ini (penempatan tetap).
 */
class OvertimeRequestUpdateRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return OvertimeScheduleRules::rules() + [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
