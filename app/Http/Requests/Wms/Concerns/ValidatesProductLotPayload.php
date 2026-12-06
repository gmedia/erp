<?php

namespace App\Http\Requests\Wms\Concerns;

use App\Http\Controllers\Wms\Concerns\ResolvesWmsScope;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Validation\Validator;

/**
 * Aturan bersama payload lot produk (T2B-PR3, #1014).
 *
 * Dipakai ProductLotStoreRequest dan ProductLotUpdateRequest agar aturan tidak terduplikasi.
 */
trait ValidatesProductLotPayload
{
    use ResolvesWmsScope;

    /**
     * Field stok dan sistem tidak boleh dikirim klien (`missing`); controller juga membuangnya (`unset`).
     *
     * @return array<string, list<string>>
     */
    protected function rejectSystemFields(): array
    {
        return [
            'qty_on_hand' => ['missing'],
            'qty_reserved' => ['missing'],
            'unit_cost' => ['missing'],
            'branch_id' => ['missing'],
        ];
    }

    /**
     * Tanggal kedaluwarsa tidak boleh mendahului tanggal produksi (pasangan efektif).
     */
    protected function assertExpiryNotBeforeManufacture(Validator $validator, mixed $manufactureDate, mixed $expiryDate): void
    {
        if ($validator->errors()->hasAny(['manufacture_date', 'expiry_date'])) {
            return;
        }

        if (! is_string($manufactureDate) || ! is_string($expiryDate) || $manufactureDate === '' || $expiryDate === '') {
            return;
        }

        if ($expiryDate < $manufactureDate) {
            $validator->errors()->add('expiry_date', __('wms.lot_expiry_before_manufacture'));
        }
    }

    /**
     * Produk harus dilacak per lot (`tracking_mode` bukan `none`).
     */
    protected function assertProductLotTracked(Validator $validator): void
    {
        if ($validator->errors()->has('product_id')) {
            return;
        }

        $productId = $this->parsePositiveId($this->input('product_id'));

        if ($productId === null) {
            return;
        }

        $trackingMode = Product::query()->whereKey($productId)->value('tracking_mode');

        if ($trackingMode === Product::TRACKING_NONE) {
            $validator->errors()->add('product_id', __('wms.product_not_lot_tracked'));
        }
    }

    /**
     * Gudang harus terhubung ke cabang (422 bila tidak).
     */
    protected function assertWarehouseHasBranch(Validator $validator): void
    {
        if ($validator->errors()->has('warehouse_id')) {
            return;
        }

        $warehouseId = $this->parsePositiveId($this->input('warehouse_id'));

        if ($warehouseId === null) {
            return;
        }

        $branchId = Warehouse::query()->whereKey($warehouseId)->value('branch_id');

        if ($branchId === null) {
            $validator->errors()->add('warehouse_id', __('wms.warehouse_branch_missing'));
        }
    }
}
