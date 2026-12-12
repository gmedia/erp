<?php

namespace App\Http\Requests\Manufacturing;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi rentang tanggal CRP (Track 6B, T6B-PR2, #1333).
 *
 * Rentang wajib berurutan dan maksimum 366 hari (anti-DoS). `branch_id`/`work_center_id` hanya
 * integer positif tanpa `exists:` agar filter di luar cakupan menghasilkan hasil kosong seragam,
 * bukan oracle keberadaan lintas perusahaan.
 */
class CapacityRequirementsPlanningRequest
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
            'work_center_id' => ['bail', 'nullable', 'integer', 'min:1'],
        ]);

        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->validated();
            $start = Carbon::parse((string) $data['start_date'])->startOfDay();
            $end = Carbon::parse((string) $data['end_date'])->startOfDay();

            if ($end->lessThan($start)) {
                $validator->errors()->add('end_date', __('manufacturing.crp_end_before_start'));

                return;
            }

            if ($start->diffInDays($end) > 365) {
                $validator->errors()->add('end_date', __('manufacturing.crp_range_too_long'));
            }
        });

        return $validator->validate();
    }
}
