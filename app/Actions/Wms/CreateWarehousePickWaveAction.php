<?php

namespace App\Actions\Wms;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use App\Services\Wms\PlanWarehousePickTasksService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Membuat gelombang picking draft beserta tugas picking berurutan bin (T5C1-PR4, #1317).
 *
 * Semua DeliveryOrder dalam satu wave wajib berada di gudang & perusahaan yang sama dan
 * berstatus draft. Satu baris DeliveryOrder hanya boleh berada pada satu wave aktif
 * (draft/released/in_progress) agar stok tidak dialokasikan dua kali.
 */
class CreateWarehousePickWaveAction
{
    private const DOCUMENT_TYPE = 'warehouse_pick_wave';

    private const PREFIX = 'WAVE';

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly PlanWarehousePickTasksService $planner,
    ) {}

    /**
     * @param  array{
     *     warehouse_id: int,
     *     picking_mode?: string,
     *     staging_bin_id?: int|null,
     *     delivery_order_ids: list<int>
     * }  $attributes
     */
    public function execute(array $attributes, User $user, int $companyId): WarehousePickWave
    {
        return TransactionRetrier::run(function () use ($attributes, $user, $companyId): WarehousePickWave {
            $warehouse = Warehouse::query()
                ->whereKey((int) $attributes['warehouse_id'])
                ->lockForUpdate()
                ->first();

            if ($warehouse === null) {
                throw new NotFoundHttpException;
            }

            $this->assertWarehouseScope($warehouse, $companyId);
            $this->assertStagingBin($attributes['staging_bin_id'] ?? null, $warehouse);

            $orderIds = array_map('intval', $attributes['delivery_order_ids']);
            // Kunci DO lebih dulu (urutan id, cegah deadlock) SEBELUM cek status draft dan
            // mengunci baris item, agar dua wave bersamaan tidak lolos cek status/duplikasi.
            $orders = DeliveryOrder::query()
                ->whereIn('id', $orderIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($orders->count() !== count(array_unique($orderIds))) {
                throw new NotFoundHttpException;
            }

            foreach ($orders as $order) {
                $this->assertOrderEligible($order, $warehouse, $companyId);
            }

            // Kunci baris item agar dua wave bersamaan tidak lolos cek duplikasi.
            $itemIds = DeliveryOrderItem::query()
                ->whereIn('delivery_order_id', $orderIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $this->assertNoActiveAssignment($itemIds);

            $wave = WarehousePickWave::query()->create([
                'company_id' => $companyId,
                'warehouse_id' => $warehouse->id,
                'wave_number' => $this->numbers->execute(
                    self::DOCUMENT_TYPE,
                    self::PREFIX,
                    $warehouse->branch_id === null ? null : (int) $warehouse->branch_id,
                    Carbon::now(),
                    $companyId,
                    WarehousePickWave::class,
                    'wave_number',
                ),
                'status' => WarehousePickWave::STATUS_DRAFT,
                'picking_mode' => $attributes['picking_mode'] ?? WarehousePickWave::PICKING_MODE_WAVE,
                'staging_bin_id' => isset($attributes['staging_bin_id']) ? (int) $attributes['staging_bin_id'] : null,
                'created_by_user_id' => (int) $user->id,
            ]);

            $this->planner->execute($wave, $orderIds);

            return $wave->refresh()->load(['warehouse', 'stagingBin', 'creator', 'tasks.product', 'tasks.lot', 'tasks.sourceBin']);
        }, 'concurrency.conflict');
    }

    private function assertWarehouseScope(Warehouse $warehouse, int $companyId): void
    {
        $warehouseCompanyId = $this->resolveCompanyId(
            $warehouse->company_id !== null ? (int) $warehouse->company_id : null,
            $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null,
            (int) $warehouse->id,
        );

        if ($warehouseCompanyId !== null && $warehouseCompanyId !== $companyId) {
            throw $this->scopeMismatch('warehouse_id');
        }
    }

    private function assertStagingBin(mixed $stagingBinId, Warehouse $warehouse): void
    {
        if ($stagingBinId === null) {
            return;
        }

        $bin = WarehouseBin::query()->whereKey((int) $stagingBinId)->first(['id', 'warehouse_id', 'is_active']);

        if ($bin === null) {
            throw new NotFoundHttpException;
        }

        if ((int) $bin->warehouse_id !== (int) $warehouse->id) {
            throw $this->scopeMismatch('staging_bin_id');
        }

        if (! $bin->is_active) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_wave_staging_bin_inactive',
                'wms_api.pick_wave_staging_bin_inactive',
            );
        }
    }

    private function assertOrderEligible(DeliveryOrder $order, Warehouse $warehouse, int $companyId): void
    {
        // DO legacy tanpa company_id: warisi cabang, lalu perusahaan default.
        $orderCompanyId = $this->resolveCompanyId(
            $order->company_id !== null ? (int) $order->company_id : null,
            $order->branch_id !== null ? (int) $order->branch_id : null,
        );

        if ((int) $order->warehouse_id !== (int) $warehouse->id
            || ($orderCompanyId !== null && $orderCompanyId !== $companyId)) {
            throw $this->scopeMismatch('delivery_order_ids');
        }

        if ($order->status !== DeliveryOrder::STATUS_DRAFT) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_wave_delivery_order_ineligible',
                'wms_api.pick_wave_delivery_order_ineligible',
            );
        }
    }

    /**
     * @param  list<int>  $itemIds
     */
    private function assertNoActiveAssignment(array $itemIds): void
    {
        if ($itemIds === []) {
            return;
        }

        $assigned = WarehousePickTask::query()
            ->whereIn('delivery_order_item_id', $itemIds)
            ->where('status', '!=', WarehousePickTask::STATUS_CANCELLED)
            ->whereHas('wave', fn ($query) => $query->whereIn('status', WarehousePickWave::ACTIVE_STATUSES))
            ->exists();

        if (! $assigned) {
            // Tugas batch tidak menyimpan delivery_order_item_id; porsi per pesanan ada di alokasi.
            $assigned = WarehousePickTaskAllocation::query()
                ->whereIn('delivery_order_item_id', $itemIds)
                ->where('status', '!=', WarehousePickTaskAllocation::STATUS_CANCELLED)
                ->whereHas(
                    'task.wave',
                    fn ($query) => $query->whereIn('status', WarehousePickWave::ACTIVE_STATUSES),
                )
                ->exists();
        }

        if ($assigned) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_task_already_assigned',
                'wms_api.pick_task_already_assigned',
            );
        }
    }

    /**
     * Perusahaan efektif record: kolom langsung -> perusahaan cabang -> perusahaan default.
     * Baris legacy tanpa `company_id` dianggap milik perusahaan default, sehingga perusahaan
     * non-default tidak bisa membuat wave atas record perusahaan default.
     */
    private function resolveCompanyId(?int $companyId, ?int $branchId, ?int $warehouseId = null): ?int
    {
        if ($companyId !== null) {
            return $companyId;
        }

        if ($branchId !== null) {
            $branchCompanyId = Branch::query()->whereKey($branchId)->value('company_id');

            if ($branchCompanyId !== null) {
                return (int) $branchCompanyId;
            }
        }

        if ($warehouseId !== null) {
            $warehouseCompanyId = WarehousePickWave::companyIdFromWarehouse($warehouseId);

            if ($warehouseCompanyId !== null) {
                return $warehouseCompanyId;
            }
        }

        return app(CompanyScopeResolver::class)->defaultCompanyId();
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
