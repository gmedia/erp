<?php

namespace App\Http\Requests\Manufacturing;

use App\Models\MrpRunLine;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi MRP Run (T4B-PR4, #1096). Dipanggil controller SETELAH cakupan cabang diperiksa (anti-oracle).
 * Tanggal `date_format:Y-m-d`, setiap `exists:` diawali `bail`, dan relasi gudang-cabang diperiksa di `after()`
 * yang berhenti bila sudah ada galat.
 */
class MrpRunRequest
{
    /**
     * @return array{horizon_date: string, branch_id?: int|null, warehouse_id?: int|null, notes?: string|null}
     *
     * @throws ValidationException
     */
    public static function create(Request $request): array
    {
        $validator = ValidatorFacade::make($request->all(), [
            'horizon_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'branch_id' => ['bail', 'sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'warehouse_id' => ['bail', 'sometimes', 'nullable', 'integer', 'exists:warehouses,id'],
            'notes' => ['bail', 'sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->validated();

            if (! empty($data['warehouse_id']) && ! empty($data['branch_id'])) {
                $warehouseBranch = Warehouse::query()->whereKey((int) $data['warehouse_id'])->value('branch_id');

                if ((int) $warehouseBranch !== (int) $data['branch_id']) {
                    $validator->errors()->add('warehouse_id', __('validation.manufacturing.mrp_warehouse_branch_mismatch'));
                }
            }
        });

        return $validator->validate();
    }

    /**
     * @return array{line_ids?: list<int>}
     *
     * @throws ValidationException
     */
    public static function generate(Request $request, int $runId): array
    {
        $validator = ValidatorFacade::make($request->all(), [
            'line_ids' => ['bail', 'sometimes', 'array', 'min:1', 'max:500'],
            'line_ids.*' => ['bail', 'integer', 'distinct'],
        ]);

        $validator->after(function (Validator $validator) use ($runId): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $ids = array_map('intval', $validator->validated()['line_ids'] ?? []);

            if ($ids !== [] && MrpRunLine::query()->where('mrp_run_id', $runId)->whereIn('id', $ids)->count() !== count($ids)) {
                $validator->errors()->add('line_ids', __('validation.manufacturing.mrp_line_mismatch'));
            }
        });

        return $validator->validate();
    }
}
