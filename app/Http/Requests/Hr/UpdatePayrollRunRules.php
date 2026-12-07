<?php

namespace App\Http\Requests\Hr;

/**
 * Aturan pembaruan payroll run: hanya catatan yang dapat diubah (T3A-PR5a, #1055).
 * Periode, cabang, dan jenis run bersifat tetap (kunci alami).
 */
final class UpdatePayrollRunRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'notes' => ['bail', 'present', 'nullable', 'string', 'max:2000'],
        ];
    }
}
