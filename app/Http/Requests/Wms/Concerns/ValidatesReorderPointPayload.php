<?php

namespace App\Http\Requests\Wms\Concerns;

use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Aturan payload bersama untuk titik pemesanan ulang (T2B-PR5, #1000).
 *
 * Dipakai StoreWarehouseReorderPointRequest dan UpdateWarehouseReorderPointRequest agar
 * aturan tidak terduplikasi. Store memakai `required`, Update memakai `sometimes` (partial update).
 */
trait ValidatesReorderPointPayload
{
    /**
     * @return array<string, mixed>
     */
    protected function reorderPointRules(bool $partial, ?WarehouseReorderPoint $current): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $warehouseId = $this->input('warehouse_id', $current?->warehouse_id);

        return [
            'warehouse_id' => [$required, 'integer', Rule::exists('warehouses', 'id')],
            'product_id' => [
                $required,
                'integer',
                Rule::exists('products', 'id'),
                Rule::unique('warehouse_reorder_points', 'product_id')
                    ->where(fn ($query) => $query->where('warehouse_id', $warehouseId))
                    ->ignore($current?->id),
            ],
            'min_qty' => [$required, 'numeric', 'min:0'],
            'max_qty' => ['nullable', 'numeric'],
            'reorder_qty' => [$required, 'numeric', 'gt:0'],
            'preferred_supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')],
            'lead_time_days' => [$partial ? 'sometimes' : 'nullable', 'integer', 'between:0,365'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Gudang harus berada di cabang yang diizinkan user, dicek sebelum aturan unik dievaluasi.
     * Gudang tidak ditemukan atau cabang lain -> 404 seragam (tidak membocorkan eksistensi).
     *
     * @throws NotFoundHttpException
     */
    protected function ensureWarehouseInAllowedBranch(mixed $warehouseId): void
    {
        if ($warehouseId === null || $warehouseId === '') {
            return;
        }

        $allowedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);

        if ($allowedBranchId === null) {
            return;
        }

        $warehouse = Warehouse::query()->whereKey((int) $warehouseId)->first(['id', 'branch_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        // Gudang tanpa cabang ditangani controller dengan 422 wms.warehouse_branch_missing.
        if ($warehouse->branch_id !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Titik yang sedang diubah harus berada di cabang yang diizinkan user.
     *
     * @throws NotFoundHttpException
     */
    protected function ensureReorderPointInAllowedBranch(WarehouseReorderPoint $point): void
    {
        $allowedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);

        if ($allowedBranchId !== null && (int) $point->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Pasangan efektif (min, max) harus tidak terbalik, termasuk nilai yang tidak dikirim (diambil dari data saat ini).
     */
    protected function assertEffectiveQuantityOrder(Validator $validator, ?WarehouseReorderPoint $current): void
    {
        $effectiveMin = $this->input('min_qty', $current?->min_qty);
        $effectiveMax = $this->exists('max_qty') ? $this->input('max_qty') : $current?->max_qty;

        if ($effectiveMin === null || $effectiveMax === null || $effectiveMin === '' || $effectiveMax === '') {
            return;
        }

        if (bccomp((string) $effectiveMax, (string) $effectiveMin, 4) < 0) {
            $validator->errors()->add('max_qty', __('wms.reorder_max_below_min'));
        }
    }
}
