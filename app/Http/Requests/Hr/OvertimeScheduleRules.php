<?php

namespace App\Http\Requests\Hr;

use App\Models\OvertimeRateConfig;
use Illuminate\Validation\Rule;

/**
 * Aturan jadwal lembur bersama (tanggal, jam, lewat tengah malam, tipe hari).
 * Dipakai oleh validasi admin, ubah draft, dan ESS agar tidak terjadi duplikasi.
 */
final class OvertimeScheduleRules
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'overtime_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'is_overnight' => ['sometimes', 'boolean'],
            'day_type' => ['required', 'string', Rule::in(OvertimeRateConfig::DAY_TYPES)],
        ];
    }
}
