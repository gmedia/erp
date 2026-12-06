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

        // Hanya ID integer valid yang masuk ke klausa unik; array/teks ditolak oleh aturan `integer`.
        $productRules = [$required, 'integer', Rule::exists('products', 'id')];

        if ($this->isDigitInteger($warehouseId)) {
            $productRules[] = Rule::unique('warehouse_reorder_points', 'product_id')
                ->where(fn ($query) => $query->where('warehouse_id', (int) $warehouseId))
                ->ignore($current?->id);
        }

        return [
            'warehouse_id' => [$required, 'integer', Rule::exists('warehouses', 'id')],
            'product_id' => $productRules,
            'min_qty' => [$required, 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,4})?$/'],
            'max_qty' => ['nullable', 'numeric', 'regex:/^\d+(\.\d{1,4})?$/'],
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

        // Non-integer (mis. array/teks) jatuh ke validasi 422, bukan 404 dari (int) cast ke 0.
        if (! $this->isDigitInteger($warehouseId)) {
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
        // Jika min/max sudah gagal validasi, jangan bandingkan nilai yang tidak valid (bccomp akan melempar).
        if ($validator->errors()->hasAny(['min_qty', 'max_qty'])) {
            return;
        }

        $effectiveMin = $this->input('min_qty', $current?->min_qty);
        $effectiveMax = $this->exists('max_qty') ? $this->input('max_qty') : $current?->max_qty;

        if ($effectiveMin === null || $effectiveMax === null || $effectiveMin === '' || $effectiveMax === '') {
            return;
        }

        if (! $this->isPlainDecimal($effectiveMin) || ! $this->isPlainDecimal($effectiveMax)) {
            return;
        }

        if (bccomp((string) $effectiveMax, (string) $effectiveMin, 4) < 0) {
            $validator->errors()->add('max_qty', __('wms.reorder_max_below_min'));
        }
    }

    /**
     * Pasangan (gudang, produk) efektif tidak boleh bentrok dengan titik lain (selain titik ini).
     * Dijalankan di after() agar partial PUT (mis. hanya warehouse_id) tidak lolos ke SQL 1062.
     */
    protected function assertUniqueEffectivePair(Validator $validator, ?WarehouseReorderPoint $current): void
    {
        if ($validator->errors()->hasAny(['warehouse_id', 'product_id'])) {
            return;
        }

        $warehouseId = $this->input('warehouse_id', $current?->warehouse_id);
        $productId = $this->input('product_id', $current?->product_id);

        if (! $this->isDigitInteger($warehouseId) || ! $this->isDigitInteger($productId)) {
            return;
        }

        $exists = WarehouseReorderPoint::query()
            ->where('warehouse_id', (int) $warehouseId)
            ->where('product_id', (int) $productId)
            ->when($current !== null, fn ($query) => $query->whereKeyNot($current->getKey()))
            ->exists();

        if ($exists) {
            $validator->errors()->add('product_id', __('wms.reorder_point_duplicate'));
        }
    }

    /**
     * Hanya angka desimal polos (mis. "10", "10.5", "0.0001") yang aman untuk bcmath.
     * Notasi ilmiah, array, bool, dan teks ditolak.
     */
    protected function isPlainDecimal(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        return is_string($value) && preg_match('/^\d+(\.\d{1,4})?$/', $value) === 1;
    }

    /**
     * Integer ID valid: int atau string digit murni.
     */
    protected function isDigitInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 0;
        }

        return is_string($value) && ctype_digit($value);
    }
}
