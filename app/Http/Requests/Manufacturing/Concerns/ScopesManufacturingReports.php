<?php

namespace App\Http\Requests\Manufacturing\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Helper bersama validasi laporan manufaktur berbasis rentang tanggal (Track 6B).
 *
 * Rentang wajib berurutan dan maksimum 366 hari (anti-DoS). Filter FK hanya
 * integer positif tanpa `exists:` agar filter di luar cakupan menghasilkan
 * hasil kosong seragam (200), bukan oracle keberadaan lintas perusahaan/cabang.
 */
trait ScopesManufacturingReports
{
    /**
     * @param  array<string, array<int, string>>  $extraRules
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    protected static function validateReportRange(
        Request $request,
        array $extraRules,
        string $endBeforeStartMessage,
        string $rangeTooLongMessage,
    ): array {
        $validator = ValidatorFacade::make($request->all(), array_merge([
            'start_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'end_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
        ], $extraRules));

        $validator->after(function (Validator $validator) use ($endBeforeStartMessage, $rangeTooLongMessage): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->validated();
            $start = Carbon::parse((string) $data['start_date'])->startOfDay();
            $end = Carbon::parse((string) $data['end_date'])->startOfDay();

            if ($end->lessThan($start)) {
                $validator->errors()->add('end_date', $endBeforeStartMessage);

                return;
            }

            if ($start->diffInDays($end) > 365) {
                $validator->errors()->add('end_date', $rangeTooLongMessage);
            }
        });

        return $validator->validate();
    }
}
