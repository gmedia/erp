<?php

namespace App\Http\Requests\Manufacturing;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\BillOfMaterial;
use App\Models\BomRouting;
use App\Models\BomVersion;
use App\Models\WorkCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi routing BOM + operasi berurutan (Track 6B, T6B-PR1, #1332), dipakai POST dan PUT parsial.
 *
 * Semua FK tenant divalidasi kepemilikannya secara ter-scope: baris perusahaan lain dan baris yang tidak
 * ada menghasilkan `422` yang identik (`manufacturing.bill_of_material_not_found` /
 * `manufacturing.work_center_not_found`) sehingga tidak ada oracle keberadaan lintas perusahaan.
 */
class SaveBomRoutingRequest
{
    private const MINUTES_REGEX = 'regex:/\A\d{1,8}(\.\d{1,2})?\z/';

    private const RUN_MINUTES_REGEX = 'regex:/\A\d{1,6}(\.\d{1,4})?\z/';

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(Request $request, ?BomRouting $current, int $companyId, ?int $scopedBranchId): array
    {
        $validator = ValidatorFacade::make($request->all(), self::rulesFor($current, $companyId));

        $validator->after(function (Validator $validator) use ($request, $current, $companyId, $scopedBranchId): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->validated();
            $billOfMaterialId = $request->exists('bill_of_material_id')
                ? (int) $request->input('bill_of_material_id')
                : $current?->bill_of_material_id;

            self::validateBillOfMaterial($validator, $billOfMaterialId, $companyId, $scopedBranchId);

            if (array_key_exists('operations', $data)) {
                self::validateWorkCenters($validator, $data['operations'], $companyId, $scopedBranchId);
            }
        });

        return $validator->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(?BomRouting $current = null, int $companyId = 0): array
    {
        $create = $current === null;
        $presence = $create ? 'required' : 'sometimes';

        return [
            'bill_of_material_id' => $create
                ? ['bail', 'required', 'integer', 'min:1']
                : ['prohibited'],
            'code' => [
                'bail',
                $presence,
                'string',
                'max:40',
                'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]*\z/',
                Rule::unique('bom_routings', 'code')
                    ->where(fn ($query) => $query->where('company_id', $companyId))
                    ->ignore($current?->id),
            ],
            'name' => ['bail', $presence, 'string', 'max:150'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'operations' => ['bail', $presence, 'array', 'min:1', 'max:100'],
            'operations.*' => ['bail', 'array'],
            'operations.*.sequence' => ['bail', 'required', 'integer', 'min:0', 'max:65535', 'distinct'],
            'operations.*.work_center_id' => ['bail', 'required', 'integer', 'min:1'],
            'operations.*.operation_name' => ['bail', 'required', 'string', 'max:150'],
            'operations.*.setup_minutes' => ['bail', 'sometimes', 'string', self::MINUTES_REGEX, 'numeric', 'min:0'],
            'operations.*.run_minutes_per_unit' => ['bail', 'sometimes', 'string', self::RUN_MINUTES_REGEX, 'numeric', 'min:0'],
            'operations.*.notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private static function validateBillOfMaterial(Validator $validator, ?int $billOfMaterialId, int $companyId, ?int $scopedBranchId): void
    {
        $line = $billOfMaterialId === null
            ? null
            : BillOfMaterial::query()->with('version.header:id,company_id,branch_id')->find($billOfMaterialId);

        if ($line === null) {
            $validator->errors()->add('bill_of_material_id', __('manufacturing.bill_of_material_not_found'));

            return;
        }

        $lineCompanyId = $line->company_id ?? $line->version->header->company_id;
        $effectiveCompanyId = $lineCompanyId !== null
            ? (int) $lineCompanyId
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($effectiveCompanyId !== $companyId) {
            $validator->errors()->add('bill_of_material_id', __('manufacturing.bill_of_material_not_found'));

            return;
        }

        // Routing hanya untuk versi BOM aktif; versi draft adalah jalur pembuatan yang paling mudah dijangkau.
        if ($line->version->status !== BomVersion::STATUS_ACTIVE) {
            $validator->errors()->add('bill_of_material_id', __('manufacturing.bom_version_must_be_active'));

            return;
        }

        // Isolasi cabang header BOM: `branch_id` null = BOM bersama yang boleh dipakai cabang mana pun.
        $headerBranchId = $line->version->header->branch_id;

        if ($scopedBranchId !== null && $headerBranchId !== null && (int) $headerBranchId !== $scopedBranchId) {
            $validator->errors()->add('bill_of_material_id', __('manufacturing.scope_mismatch'));
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $operations
     */
    private static function validateWorkCenters(Validator $validator, array $operations, int $companyId, ?int $scopedBranchId): void
    {
        $ids = array_values(array_unique(array_map(
            fn (array $operation): int => (int) ($operation['work_center_id'] ?? 0),
            $operations,
        )));

        $centers = WorkCenter::query()->whereIn('id', $ids)->get()->keyBy('id');

        foreach ($operations as $index => $operation) {
            $center = $centers->get((int) ($operation['work_center_id'] ?? 0));
            $field = "operations.{$index}.work_center_id";

            if ($center === null || (int) $center->company_id !== $companyId) {
                $validator->errors()->add($field, __('manufacturing.work_center_not_found'));

                continue;
            }

            if (! $center->is_active) {
                $validator->errors()->add($field, __('manufacturing.work_center_inactive'));

                continue;
            }

            // Work center lintas cabang (bukan data bersama `branch_id` null) tidak boleh dipakai.
            if ($scopedBranchId !== null && $center->branch_id !== null && (int) $center->branch_id !== $scopedBranchId) {
                $validator->errors()->add($field, __('manufacturing.work_center_not_found'));
            }
        }
    }
}
