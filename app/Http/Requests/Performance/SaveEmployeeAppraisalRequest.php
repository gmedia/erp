<?php

namespace App\Http\Requests\Performance;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi penilaian karyawan (T6D-PR3, #1393). Status, skor total, dan timestamp transisi
 * dikeluarkan dari CRUD (diisi aksi submit/calibrate/finalize). Keunikan `(siklus, karyawan)`
 * dan kepemilikan tenant dicek di controller sebelum validasi.
 */
class SaveEmployeeAppraisalRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];
        $optional = ['sometimes', 'nullable'];

        return [
            'appraisal_cycle_id' => ['bail', ...$required, 'integer', 'min:1'],
            'employee_id' => ['bail', ...$required, 'integer', 'min:1'],
            'reviewer_user_id' => ['bail', ...$optional, 'integer', 'min:1'],
            'notes' => ['bail', ...$optional, 'string', 'max:2000'],
            'scores' => ['bail', 'sometimes', 'array', 'max:200'],
            'scores.*.kpi_indicator_id' => ['bail', 'required', 'integer', 'min:1', 'distinct'],
            'scores.*.score' => ['bail', 'required', 'numeric', 'min:0', 'max:100000', 'regex:/\A\d{1,6}(\.\d{1,2})?\z/'],
            // Dikeluarkan dari CRUD: diisi aksi khusus, bukan klien.
            'status' => ['prohibited'],
            'total_score' => ['prohibited'],
            'submitted_at' => ['prohibited'],
            'calibrated_at' => ['prohibited'],
            'finalized_at' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('POST'));
    }
}
