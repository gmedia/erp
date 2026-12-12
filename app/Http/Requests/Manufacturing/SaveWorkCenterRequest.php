<?php

namespace App\Http\Requests\Manufacturing;

use App\Models\WorkCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validasi master Work Center (Track 6B, T6B-PR1, #1332), dipakai POST (buat) dan PUT (ubah parsial).
 *
 * Angka wajib string/angka desimal polos; notasi ilmiah (`1e5`) dan overflow kolom desimal ditolak regex.
 * Cakupan perusahaan/cabang diperiksa controller SEBELUM validasi (anti-oracle).
 */
class SaveWorkCenterRequest
{
    private const CAPACITY_REGEX = 'regex:/\A\d{1,4}(\.\d{1,2})?\z/';

    private const PERCENT_REGEX = 'regex:/\A\d{1,3}(\.\d{1,2})?\z/';

    private const RATE_REGEX = 'regex:/\A\d{1,16}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(Request $request, ?WorkCenter $current, int $companyId): array
    {
        return ValidatorFacade::make($request->all(), self::rulesFor($current, $companyId))->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(?WorkCenter $current = null, int $companyId = 0): array
    {
        $create = $current === null;
        $presence = $create ? 'required' : 'sometimes';

        return [
            'code' => [
                'bail',
                $presence,
                'string',
                'max:40',
                'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]*\z/',
                Rule::unique('work_centers', 'code')
                    ->where(fn ($query) => $query->where('company_id', $companyId))
                    ->ignore($current?->id),
            ],
            'name' => ['bail', $presence, 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'capacity_hours_per_day' => ['bail', $presence, 'string', self::CAPACITY_REGEX, 'numeric', 'min:0', 'max:9999.99'],
            'working_days_per_week' => ['bail', $presence, 'integer', 'min:1', 'max:7'],
            'efficiency_pct' => ['bail', $presence, 'string', self::PERCENT_REGEX, 'numeric', 'min:0', 'max:100'],
            'setup_rate_per_hour' => ['bail', 'sometimes', 'string', self::RATE_REGEX, 'numeric', 'min:0'],
            'run_rate_per_hour' => ['bail', 'sometimes', 'string', self::RATE_REGEX, 'numeric', 'min:0'],
            'overhead_rate_per_hour' => ['bail', 'sometimes', 'string', self::RATE_REGEX, 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
