<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi CRUD aturan directed putaway (T5C1-PR2, #1310).
 *
 * Cakupan perusahaan/cabang dan konsistensi gudang-zona-kategori ditegakkan controller
 * (404 anti-IDOR untuk record lintas perusahaan, 422 untuk FK payload lintas gudang).
 */
class WarehousePutawayRuleRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return $this->indexRules();
        }

        $isUpdate = $this->isMethod('put') || $this->isMethod('patch');
        $required = $isUpdate ? 'sometimes' : 'required';

        return [
            'warehouse_id' => [$required, 'integer', Rule::exists('warehouses', 'id')],
            'name' => [$required, 'string', 'max:120'],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:999999'],
            'product_category_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')],
            'required_temperature_class' => ['nullable', Rule::in(WarehouseLocationRequest::TEMPERATURE_CLASSES)],
            'target_zone_id' => ['nullable', 'integer', Rule::exists('warehouse_zones', 'id')],
            'target_bin_type' => ['sometimes', Rule::in(WarehouseLocationRequest::BIN_TYPES)],
            'prefer_same_product_bin' => ['sometimes', 'boolean'],
            'prefer_same_lot_bin' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function indexRules(): array
    {
        return [
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')],
            'product_category_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}
