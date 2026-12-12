<?php

namespace App\Http\Requests\Manufacturing;

use App\Http\Requests\Manufacturing\Concerns\ScopesManufacturingReports;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Validasi laporan Standard-vs-Actual Production Cost Variance (Track 6B, T6B-PR7, #1345).
 *
 * Rentang wajib berurutan dan maksimum 366 hari (anti-DoS). `branch_id`/`production_order_id`
 * hanya integer positif tanpa `exists:` agar filter di luar cakupan menghasilkan hasil kosong
 * seragam (200), bukan oracle keberadaan lintas perusahaan/cabang.
 */
class ProductionCostVarianceRequest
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
            ['production_order_id' => ['bail', 'nullable', 'integer', 'min:1']],
            __('manufacturing.cost_variance_end_before_start'),
            __('manufacturing.cost_variance_range_too_long'),
        );
    }
}
