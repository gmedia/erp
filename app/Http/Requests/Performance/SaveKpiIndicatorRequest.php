<?php

namespace App\Http\Requests\Performance;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi indikator KPI (T6D-PR3, #1393). Bobot data-driven (0 < weight <= 100). Keunikan
 * `(company_id, code)` dicek di controller terhadap perusahaan aktif.
 */
class SaveKpiIndicatorRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];
        $optional = ['sometimes', 'required'];

        return [
            'code' => ['bail', ...$required, 'string', 'max:40', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_\-]*\z/'],
            'name' => ['bail', ...$required, 'string', 'max:150'],
            'weight' => ['bail', ...$required, 'numeric', 'gt:0', 'max:100', 'regex:/\A\d{1,3}(\.\d{1,4})?\z/'],
            'max_score' => ['bail', ...$optional, 'numeric', 'gt:0', 'max:100000', 'regex:/\A\d{1,6}(\.\d{1,2})?\z/'],
            'is_active' => ['bail', ...$optional, 'boolean'],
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
