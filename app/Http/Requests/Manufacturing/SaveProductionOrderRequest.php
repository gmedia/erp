<?php

namespace App\Http\Requests\Manufacturing;

use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\ProductionOrder;
use App\Models\ProductLot;
use App\Models\SalesOrder;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi perintah produksi draft (T4B-PR3a, #1084), dipakai POST dan PUT.
 *
 * Dipanggil dari controller SETELAH pemeriksaan cakupan cabang (anti-oracle lintas cabang). Angka memakai
 * regex ketat (tanpa notasi ilmiah), setiap aturan `exists:` diawali `bail` agar input array tidak pernah HTTP 500,
 * dan relasi lintas-tabel (versi BOM milik produk, gudang/lot/SO sama cabang, lot milik produk baris) diperiksa
 * di callback `after()` yang berhenti bila ada galat sebelumnya.
 */
class SaveProductionOrderRequest
{
    private const QUANTITY_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    private const ITEM_QUANTITY_REGEX = 'regex:/\A\d{1,11}(\.\d{1,4})?\z/';

    private const WASTE_REGEX = 'regex:/\A\d{1,3}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed> data tervalidasi
     *
     * @throws ValidationException
     */
    public static function validate(Request $request, ?ProductionOrder $current = null, ?int $branchId = null): array
    {
        $validator = ValidatorFacade::make($request->all(), self::rulesFor($current));

        $validator->after(function (Validator $validator) use ($current, $branchId): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            self::validateRelations($validator, $validator->validated(), $current, $branchId ?? $current?->branch_id);
        });

        return $validator->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(?ProductionOrder $current = null): array
    {
        $create = $current === null;
        $presence = $create ? 'required' : 'sometimes';

        return [
            'product_id' => $create
                ? ['bail', 'required', 'integer', Rule::exists('products', 'id')->whereIn('type', ['finished_good', 'work_in_progress'])]
                : ['prohibited'],
            'branch_id' => $create ? ['bail', 'nullable', 'integer', 'exists:branches,id'] : ['prohibited'],
            'quantity' => ['bail', $presence, 'string', self::QUANTITY_REGEX, 'numeric', 'gt:0'],
            'unit_id' => ['bail', 'nullable', 'integer', 'exists:units,id'],
            'bom_version_id' => ['bail', 'nullable', 'integer', 'exists:bom_versions,id'],
            'source_warehouse_id' => ['bail', 'nullable', 'integer', 'exists:warehouses,id'],
            'target_warehouse_id' => ['bail', 'nullable', 'integer', 'exists:warehouses,id'],
            'department_id' => ['bail', 'nullable', 'integer', 'exists:departments,id'],
            'sales_order_id' => ['bail', 'nullable', 'integer', 'exists:sales_orders,id'],
            'planned_start_date' => ['bail', $presence, 'date_format:Y-m-d'],
            'planned_end_date' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['bail', 'sometimes', 'array', 'min:1', 'max:200'],
            'items.*' => ['bail', 'array'],
            'items.*.product_id' => ['bail', 'required', 'integer', Rule::exists('products', 'id')->whereNot('type', 'service')],
            'items.*.quantity_planned' => ['bail', 'required', 'string', self::ITEM_QUANTITY_REGEX, 'numeric', 'gt:0'],
            'items.*.waste_percentage' => ['bail', 'sometimes', 'required', 'string', self::WASTE_REGEX, 'numeric', 'between:0,100'],
            'items.*.unit_id' => ['bail', 'nullable', 'integer', 'exists:units,id'],
            'items.*.warehouse_id' => ['bail', 'nullable', 'integer', 'exists:warehouses,id'],
            'items.*.product_lot_id' => ['bail', 'nullable', 'integer', 'exists:product_lots,id'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function validateRelations(Validator $validator, array $data, ?ProductionOrder $current, ?int $branchId): void
    {
        $productId = (int) ($data['product_id'] ?? $current?->product_id);

        // array_key_exists: `null` eksplisit berarti mengosongkan tanggal selesai, bukan memakai nilai lama.
        $end = array_key_exists('planned_end_date', $data) ? $data['planned_end_date'] : $current?->planned_end_date?->toDateString();
        $start = array_key_exists('planned_start_date', $data) ? $data['planned_start_date'] : $current?->planned_start_date?->toDateString();

        if (is_string($start) && is_string($end) && $end < $start) {
            $validator->errors()->add('planned_end_date', __('validation.manufacturing.production_order_date_range'));
        }

        if (isset($data['bom_version_id'])) {
            self::validateBomVersion($validator, (int) $data['bom_version_id'], $productId, $branchId);
        }

        foreach (['source_warehouse_id', 'target_warehouse_id'] as $field) {
            if (isset($data[$field])) {
                self::validateWarehouse($validator, $field, (int) $data[$field], $branchId);
            }
        }

        if (isset($data['sales_order_id']) && $branchId !== null
            && (int) SalesOrder::query()->whereKey((int) $data['sales_order_id'])->value('branch_id') !== $branchId) {
            $validator->errors()->add('sales_order_id', __('validation.manufacturing.production_order_branch_mismatch'));
        }

        $defaultWarehouseId = $data['source_warehouse_id'] ?? $current?->source_warehouse_id;

        foreach (($data['items'] ?? []) as $index => $item) {
            if (isset($item['warehouse_id'])) {
                self::validateWarehouse($validator, "items.{$index}.warehouse_id", (int) $item['warehouse_id'], $branchId);
            }

            if (isset($item['product_lot_id'])) {
                $effectiveWarehouseId = $item['warehouse_id'] ?? $defaultWarehouseId;
                self::validateLot(
                    $validator,
                    $index,
                    (int) $item['product_lot_id'],
                    (int) $item['product_id'],
                    $branchId,
                    $effectiveWarehouseId !== null ? (int) $effectiveWarehouseId : null,
                );
            }
        }
    }

    private static function validateBomVersion(Validator $validator, int $versionId, int $productId, ?int $branchId): void
    {
        $version = BomVersion::query()
            ->with('header:id,finished_product_id,branch_id,company_id,is_active')
            ->find($versionId);

        if ($version === null || (int) $version->header->finished_product_id !== $productId) {
            $validator->errors()->add('bom_version_id', __('validation.manufacturing.production_order_bom_mismatch'));

            return;
        }

        $header = $version->header;

        if (! $header->is_active) {
            $validator->errors()->add('bom_version_id', __('validation.manufacturing.production_order_bom_not_active'));

            return;
        }

        if ($branchId !== null) {
            $branchCompanyId = Branch::query()->whereKey($branchId)->value('company_id');
            $otherBranch = $header->branch_id !== null && (int) $header->branch_id !== $branchId;
            $otherCompany = $header->company_id !== null && $branchCompanyId !== null && (int) $header->company_id !== (int) $branchCompanyId;

            if ($otherBranch || $otherCompany) {
                $validator->errors()->add('bom_version_id', __('validation.manufacturing.production_order_branch_mismatch'));

                return;
            }
        }

        if ($version->status !== BomVersion::STATUS_ACTIVE) {
            $validator->errors()->add('bom_version_id', __('validation.manufacturing.production_order_bom_not_active'));
        }
    }

    private static function validateWarehouse(Validator $validator, string $field, int $warehouseId, ?int $branchId): void
    {
        if ($branchId === null) {
            return;
        }

        if ((int) Warehouse::query()->whereKey($warehouseId)->value('branch_id') !== $branchId) {
            $validator->errors()->add($field, __('validation.manufacturing.production_order_branch_mismatch'));
        }
    }

    private static function validateLot(Validator $validator, int|string $index, int $lotId, int $productId, ?int $branchId, ?int $warehouseId): void
    {
        $lot = ProductLot::query()->find($lotId);

        if ($lot === null || (int) $lot->product_id !== $productId) {
            $validator->errors()->add("items.{$index}.product_lot_id", __('validation.manufacturing.production_order_lot_product_mismatch'));

            return;
        }

        if ($branchId !== null && (int) $lot->branch_id !== $branchId) {
            $validator->errors()->add("items.{$index}.product_lot_id", __('validation.manufacturing.production_order_branch_mismatch'));

            return;
        }

        if ($warehouseId !== null && (int) $lot->warehouse_id !== $warehouseId) {
            $validator->errors()->add("items.{$index}.product_lot_id", __('validation.manufacturing.production_order_branch_mismatch'));
        }
    }
}
