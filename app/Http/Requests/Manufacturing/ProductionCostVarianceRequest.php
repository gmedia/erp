<?php

namespace App\Http\Requests\Manufacturing;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi laporan Standard-vs-Actual Production Cost Variance (Track 6B, T6B-PR7, #1345).
 *
 * Rentang wajib berurutan dan maksimum 366 hari (anti-DoS). `branch_id`/`production_order_id`
 * hanya integer positif tanpa `exists:` agar filter di luar cakupan menghasilkan hasil kosong
 * seragam (200), bukan oracle keberadaan lintas perusahaan/cabang.
 */
class ProductionCostVarianceRequest
{
    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(Request $request): array
    {
        $validator = ValidatorFacade::make($request->all(), [
            'start_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'end_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'production_order_id' => ['bail', 'nullable', 'integer', 'min:1'],
        ]);

        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->validated();
            $start = Carbon::parse((string) $data['start_date'])->startOfDay();
            $end = Carbon::parse((string) $data['end_date'])->startOfDay();

            if ($end->lessThan($start)) {
                $validator->errors()->add('end_date', __('manufacturing.cost_variance_end_before_start'));

                return;
            }

            if ($start->diffInDays($end) > 365) {
                $validator->errors()->add('end_date', __('manufacturing.cost_variance_range_too_long'));
            }
        });

        return $validator->validate();
    }
}
