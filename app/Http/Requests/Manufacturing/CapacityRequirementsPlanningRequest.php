<?php

namespace App\Http\Requests\Manufacturing;

use App\Http\Requests\Manufacturing\Concerns\ScopesManufacturingReports;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Validasi rentang tanggal CRP (Track 6B, T6B-PR2, #1333).
 *
 * Rentang wajib berurutan dan maksimum 366 hari (anti-DoS). `branch_id`/`work_center_id` hanya
 * integer positif tanpa `exists:` agar filter di luar cakupan menghasilkan hasil kosong seragam,
 * bukan oracle keberadaan lintas perusahaan.
 */
class CapacityRequirementsPlanningRequest
{
    use ScopesManufacturingReports;

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(Request $request): array
    {
        return self::validateReportRange(
            $request,
            ['work_center_id' => ['bail', 'nullable', 'integer', 'min:1']],
            __('manufacturing.crp_end_before_start'),
            __('manufacturing.crp_range_too_long'),
        );
    }
}
