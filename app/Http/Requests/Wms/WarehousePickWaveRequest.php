<?php

namespace App\Http\Requests\Wms;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Branch;
use App\Models\DeliveryOrder;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Validasi wave picking (T5C1-PR4, #1317).
 *
 * Otorisasi record route-bound dijalankan di `authorize()` SEBELUM aturan validasi,
 * sehingga ULID wave/tugas milik perusahaan atau cabang lain selalu 404 (anti-IDOR).
 * Payload FK yang lintas perusahaan/gudang menghasilkan 422.
 */
class WarehousePickWaveRequest extends AuthorizedFormRequest
{
    /**
     * @var list<string>
     */
    public const STATUSES = [
        WarehousePickWave::STATUS_DRAFT,
        WarehousePickWave::STATUS_RELEASED,
        WarehousePickWave::STATUS_IN_PROGRESS,
        WarehousePickWave::STATUS_COMPLETED,
        WarehousePickWave::STATUS_CANCELLED,
    ];

    public function authorize(): bool
    {
        $wave = $this->route('warehousePickWave');

        if ($wave instanceof WarehousePickWave) {
            $this->assertWaveVisible($wave);
            $this->assertTaskBelongsToWave($wave);
        }

        if (! $this->isMethodSafe()) {
            $this->assertPayloadScope();
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->routeIs('warehouse-pick-waves.eligible-delivery-orders')) {
            return [
                'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            ];
        }

        if ($this->isMethodSafe()) {
            return [
                'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
                'status' => ['nullable', Rule::in(self::STATUSES)],
                'picking_mode' => ['nullable', Rule::in(WarehousePickWave::PICKING_MODES)],
                'search' => ['nullable', 'string', 'max:255'],
                'page' => ['nullable', 'integer', 'min:1'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            ];
        }

        if ($this->isMethod('post') && $this->routeIs('warehouse-pick-waves.store')) {
            return [
                'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
                'picking_mode' => ['sometimes', Rule::in(WarehousePickWave::PICKING_MODES)],
                'staging_bin_id' => ['nullable', 'integer', 'exists:warehouse_bins,id'],
                'delivery_order_ids' => ['required', 'array', 'min:1', 'max:100'],
                'delivery_order_ids.*' => ['required', 'integer', 'distinct', 'exists:delivery_orders,id'],
            ];
        }

        if ($this->routeIs('warehouse-pick-waves.confirm-pick')) {
            return [
                'picked_qty' => ['required', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
                'bin_code' => ['nullable', 'string', 'max:80'],
                'product_code' => ['nullable', 'string', 'max:80'],
                'lot_number' => ['nullable', 'string', 'max:80'],
            ];
        }

        if ($this->routeIs('warehouse-pick-waves.confirm-sortation')) {
            return [
                'allocations' => ['required', 'array', 'min:1', 'max:200'],
                'allocations.*.ulid' => ['required', 'string', 'size:26', 'distinct'],
                'allocations.*.sorted_qty' => ['nullable', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            ];
        }

        return [];
    }

    private function assertWaveVisible(WarehousePickWave $wave): void
    {
        if ((int) $wave->company_id !== $this->activeCompanyId()) {
            throw new NotFoundHttpException;
        }

        $warehouse = Warehouse::query()
            ->whereKey($wave->warehouse_id)
            ->first(['id', 'branch_id', 'company_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function assertTaskBelongsToWave(WarehousePickWave $wave): void
    {
        $task = $this->route('warehousePickTask');

        if ($task instanceof WarehousePickTask && (int) $task->warehouse_pick_wave_id !== (int) $wave->id) {
            throw new NotFoundHttpException;
        }
    }

    private function assertPayloadScope(): void
    {
        $warehouseId = $this->input('warehouse_id');

        if ($warehouseId !== null) {
            $warehouse = Warehouse::query()
                ->whereKey((int) $warehouseId)
                ->first(['id', 'branch_id', 'company_id']);

            if ($warehouse === null) {
                throw new NotFoundHttpException;
            }

            $allowedBranchId = $this->allowedBranchId();

            if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
                throw new NotFoundHttpException;
            }

            $companyId = $warehouse->company_id !== null
                ? (int) $warehouse->company_id
                : $this->companyIdFromBranch($warehouse->branch_id);

            if ($companyId !== null && $companyId !== $this->activeCompanyId()) {
                throw $this->scopeMismatch('warehouse_id');
            }
        }

        $stagingBinId = $this->input('staging_bin_id');

        if ($stagingBinId !== null && $warehouseId !== null) {
            $bin = WarehouseBin::query()->whereKey((int) $stagingBinId)->first(['id', 'warehouse_id']);

            if ($bin === null) {
                throw new NotFoundHttpException;
            }

            if ((int) $bin->warehouse_id !== (int) $warehouseId) {
                throw $this->scopeMismatch('staging_bin_id');
            }
        }

        $orderIds = $this->input('delivery_order_ids');

        if (is_array($orderIds) && $warehouseId !== null) {
            $orders = DeliveryOrder::query()
                ->whereIn('id', array_map('intval', $orderIds))
                ->get(['id', 'warehouse_id', 'company_id']);

            foreach ($orders as $order) {
                $orderCompanyId = $order->company_id === null ? null : (int) $order->company_id;

                if ((int) $order->warehouse_id !== (int) $warehouseId
                    || ($orderCompanyId !== null && $orderCompanyId !== $this->activeCompanyId())) {
                    throw $this->scopeMismatch('delivery_order_ids');
                }
            }
        }
    }

    private function companyIdFromBranch(mixed $branchId): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $companyId = Branch::query()->whereKey((int) $branchId)->value('company_id');

        return $companyId === null ? null : (int) $companyId;
    }

    private function activeCompanyId(): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return $companyId ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }

    private function allowedBranchId(): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeCompanyId(),
        );
    }

    private function scopeMismatch(string $field): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'wms.pick_wave_scope_mismatch',
            'wms_api.pick_wave_scope_mismatch',
            ['field' => $field],
        );
    }
}
