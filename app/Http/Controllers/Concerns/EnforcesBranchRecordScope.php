<?php

namespace App\Http\Controllers\Concerns;

use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pembatasan cabang untuk record yang dilindungi (Aset, Purchase Order).
 *
 * Melengkapi {@see ResolvesBranchScope}: trait itu menentukan cabang yang boleh
 * diakses, trait ini menerapkannya ke query, record tunggal, dan payload tulis.
 *
 * - Record di luar cabang -> 404 (tidak membocorkan keberadaan record cabang lain).
 * - Payload yang memindahkan record ke cabang lain -> 403.
 * - $allowedBranchId null = tanpa batasan (view_all_branches / tanpa cabang).
 */
trait EnforcesBranchRecordScope
{
    protected function ensureRecordInAllowedBranch(?int $recordBranchId, ?int $allowedBranchId): void
    {
        if ($allowedBranchId !== null && $recordBranchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    protected function ensureTargetBranchAllowed(?int $targetBranchId, ?int $allowedBranchId): void
    {
        if ($allowedBranchId !== null && $targetBranchId !== null && $targetBranchId !== $allowedBranchId) {
            throw new AuthorizationException;
        }
    }

    /**
     * PO tidak punya branch_id; cabangnya berasal dari warehouse.
     */
    protected function ensurePurchaseOrderInAllowedBranch(PurchaseOrder $purchaseOrder, ?int $allowedBranchId): void
    {
        $this->ensureRecordInAllowedBranch($purchaseOrder->warehouse->branch_id, $allowedBranchId);
    }

    /**
     * Gudang tujuan PO (store/update) harus berada di cabang yang diizinkan.
     */
    protected function ensureWarehouseInAllowedBranch(?int $warehouseId, ?int $allowedBranchId): void
    {
        if ($allowedBranchId === null || $warehouseId === null) {
            return;
        }

        $branchId = Warehouse::query()->whereKey($warehouseId)->value('branch_id');

        $this->ensureTargetBranchAllowed($branchId, $allowedBranchId);
    }
}
