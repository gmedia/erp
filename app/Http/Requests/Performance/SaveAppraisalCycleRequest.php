<?php

namespace App\Http\Requests\Performance;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi siklus penilaian (T6D-PR3, #1393). Hanya bentuk data: keunikan
 * `(company_id, name, period_start)` dicek di controller terhadap perusahaan aktif, dan
 * `status` dikeluarkan dari CRUD (transisi lewat aksi khusus agar bobot KPI tervalidasi).
 */
class SaveAppraisalCycleRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];

        return [
            'name' => ['bail', ...$required, 'string', 'max:150'],
            'period_start' => ['bail', ...$required, 'date_format:Y-m-d'],
            'period_end' => ['bail', ...$required, 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            // Dikeluarkan dari CRUD: transisi status hanya lewat aksi khusus.
            'status' => ['prohibited'],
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
