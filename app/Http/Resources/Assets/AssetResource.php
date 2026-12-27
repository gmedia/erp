<?php

namespace App\Http\Resources\Assets;

use App\Http\Resources\AssetDepreciationLines\AssetDepreciationLineResource;
use App\Http\Resources\AssetMaintenances\AssetMaintenanceResource;
use App\Http\Resources\AssetMovements\AssetMovementResource;
use App\Http\Resources\AssetStocktakeItems\AssetStocktakeItemResource;
use App\Http\Resources\Concerns\ExposesCustomFields;
use App\Models\Asset;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property Asset $resource */
/**
 * @mixin Asset
 */
class AssetResource extends JsonResource
{
    use ExposesCustomFields;

    public function toArray($request): array
    {
        $deepLinkScheme = trim((string) config('vehicle_loan.deep_link_scheme'));

        $data = [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'qrcode_url' => config('app.endpoint') . '/assets/' . $this->resource->ulid,
            'qrcode_deep_link' => $deepLinkScheme !== ''
                ? $deepLinkScheme . '://assets/' . $this->resource->ulid
                : null,
            'asset_code' => $this->resource->asset_code,
            'name' => $this->resource->name,
            'asset_category_id' => $this->resource->asset_category_id,
            'asset_model_id' => $this->resource->asset_model_id,
            'branch_id' => $this->resource->branch_id,
            'asset_location_id' => $this->resource->asset_location_id,
            'department_id' => $this->resource->department_id,
            'employee_id' => $this->resource->employee_id,
            'supplier_id' => $this->resource->supplier_id,
            'serial_number' => $this->resource->serial_number,
            'barcode' => $this->resource->barcode,

            'category' => [
                'id' => $this->resource->asset_category_id,
                'name' => $this->resource->category?->name,
            ],
            'model' => [
                'id' => $this->resource->asset_model_id,
                'name' => $this->resource->model?->model_name,
                'model_name' => $this->resource->model?->model_name,
            ],
            'branch' => [
                'id' => $this->resource->branch_id,
                'name' => $this->resource->branch?->name,
            ],
            'location' => [
                'id' => $this->resource->asset_location_id,
                'name' => $this->resource->location?->name,
            ],
            'department' => [
                'id' => $this->resource->department_id,
                'name' => $this->resource->department?->name,
            ],
            'employee' => [
                'id' => $this->resource->employee_id,
                'name' => $this->resource->employee?->name,
            ],
            'supplier' => [
                'id' => $this->resource->supplier_id,
                'name' => $this->resource->supplier?->name,
            ],

            'purchase_date' => $this->resource->purchase_date?->toIso8601String(),
            'purchase_cost' => (string) $this->resource->purchase_cost,
            'currency' => $this->resource->currency,
            'warranty_end_date' => $this->resource->warranty_end_date?->toIso8601String(),

            'status' => $this->resource->status,
            'condition' => $this->resource->condition,
            'notes' => $this->resource->notes,

            'depreciation_method' => $this->resource->depreciation_method,
            'depreciation_start_date' => $this->resource->depreciation_start_date?->toIso8601String(),
            'useful_life_months' => $this->resource->useful_life_months,
            'salvage_value' => (string) $this->resource->salvage_value,
            'accumulated_depreciation' => (string) $this->resource->accumulated_depreciation,
            'book_value' => (string) $this->resource->book_value,

            'depreciation_expense_account_id' => $this->resource->depreciation_expense_account_id,
            'accumulated_depr_account_id' => $this->resource->accumulated_depr_account_id,
            'depreciation_expense_account' => $this->whenLoaded(
                'depreciationExpenseAccount',
                fn (): ?array => $this->resource->depreciationExpenseAccount?->only(['id', 'code', 'name']),
            ),
            'accumulated_depr_account' => $this->whenLoaded(
                'accumulatedDepreciationAccount',
                fn (): ?array => $this->resource->accumulatedDepreciationAccount?->only(['id', 'code', 'name']),
            ),

            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),

            'movements' => AssetMovementResource::collection($this->whenLoaded('movements')),
            'maintenances' => AssetMaintenanceResource::collection($this->whenLoaded('maintenances')),
            'stocktake_items' => AssetStocktakeItemResource::collection($this->whenLoaded('stocktakeItems')),
            'depreciation_lines' => AssetDepreciationLineResource::collection($this->whenLoaded('depreciationLines')),
        ];

        $customFields = $this->customFieldsPayload($request);

        if ($customFields !== null) {
            $data['custom_fields'] = $customFields;
        }

        return $data;
    }

    protected function customFieldEntity(): string
    {
        return 'assets';
    }
}
