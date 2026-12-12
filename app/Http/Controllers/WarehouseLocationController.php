<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Wms\WarehouseLocationRequest;
use App\Http\Resources\Wms\WarehouseLocationResource;
use App\Models\DeliveryOrderItem;
use App\Models\GoodsReceiptItem;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use App\Models\WarehousePutawayRule;
use App\Models\WarehouseRack;
use App\Models\WarehouseZone;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * CRUD hierarki lokasi gudang Zone -> Rack -> Bin (T5C1-PR1, #1309).
 *
 * Aditif di atas modul Inventory/P2P existing: `stock_movements.warehouse_id` tetap wajib,
 * sedangkan `warehouse_bin_id` opsional. Semua record baru dikunci ke perusahaan aktif dan
 * cabang gudangnya. Record lintas perusahaan -> 404 (anti-IDOR); payload FK lintas
 * perusahaan/gudang -> 422; lokasi yang masih dipakai -> 422.
 */
class WarehouseLocationController extends Controller
{
    use ResolvesCompanyScope;

    public function zoneIndex(WarehouseLocationRequest $request): JsonResponse
    {
        return $this->indexLocations($request, WarehouseZone::class);
    }

    public function zoneStore(WarehouseLocationRequest $request): JsonResponse
    {
        return $this->storeLocation($request, WarehouseZone::class);
    }

    public function zoneShow(Request $request, WarehouseZone $warehouseZone): JsonResponse
    {
        return $this->showLocation($request, $warehouseZone);
    }

    public function zoneUpdate(WarehouseLocationRequest $request, WarehouseZone $warehouseZone): JsonResponse
    {
        return $this->updateLocation($request, $warehouseZone);
    }

    public function zoneDestroy(Request $request, WarehouseZone $warehouseZone): JsonResponse
    {
        $this->ensureRecordAccessible($request, $warehouseZone);

        if (
            WarehouseRack::query()->where('warehouse_zone_id', $warehouseZone->id)->exists()
            || WarehouseBin::query()->where('warehouse_zone_id', $warehouseZone->id)->exists()
            || WarehousePutawayRule::query()->where('target_zone_id', $warehouseZone->id)->exists()
        ) {
            throw $this->locationInUse();
        }

        $warehouseZone->delete();

        return response()->json(null, 204);
    }

    public function rackIndex(WarehouseLocationRequest $request): JsonResponse
    {
        return $this->indexLocations($request, WarehouseRack::class);
    }

    public function rackStore(WarehouseLocationRequest $request): JsonResponse
    {
        return $this->storeLocation($request, WarehouseRack::class);
    }

    public function rackShow(Request $request, WarehouseRack $warehouseRack): JsonResponse
    {
        return $this->showLocation($request, $warehouseRack);
    }

    public function rackUpdate(WarehouseLocationRequest $request, WarehouseRack $warehouseRack): JsonResponse
    {
        return $this->updateLocation($request, $warehouseRack);
    }

    public function rackDestroy(Request $request, WarehouseRack $warehouseRack): JsonResponse
    {
        $this->ensureRecordAccessible($request, $warehouseRack);

        if (WarehouseBin::query()->where('warehouse_rack_id', $warehouseRack->id)->exists()) {
            throw $this->locationInUse();
        }

        $warehouseRack->delete();

        return response()->json(null, 204);
    }

    public function binIndex(WarehouseLocationRequest $request): JsonResponse
    {
        return $this->indexLocations($request, WarehouseBin::class);
    }

    public function binStore(WarehouseLocationRequest $request): JsonResponse
    {
        return $this->storeLocation($request, WarehouseBin::class);
    }

    public function binShow(Request $request, WarehouseBin $warehouseBin): JsonResponse
    {
        return $this->showLocation($request, $warehouseBin);
    }

    public function binUpdate(WarehouseLocationRequest $request, WarehouseBin $warehouseBin): JsonResponse
    {
        return $this->updateLocation($request, $warehouseBin);
    }

    public function binDestroy(Request $request, WarehouseBin $warehouseBin): JsonResponse
    {
        $this->ensureRecordAccessible($request, $warehouseBin);

        if (StockMovement::query()->where('warehouse_bin_id', $warehouseBin->id)->exists()) {
            throw $this->locationInUse();
        }

        // FK goods_receipt_items/delivery_order_items.warehouse_bin_id bersifat RESTRICT: tolak 422 in-use.
        if (
            GoodsReceiptItem::query()->where('warehouse_bin_id', $warehouseBin->id)->exists()
            || DeliveryOrderItem::query()->where('warehouse_bin_id', $warehouseBin->id)->exists()
        ) {
            throw ApiErrorException::translated(
                422,
                'wms.bin_has_stock_documents',
                'wms_api.bin_has_stock_documents',
            );
        }

        // FK wave/tugas picking memakai RESTRICT: tolak dengan 422 in-use, bukan 500.
        $usedByPickWave = WarehousePickWave::query()->where('staging_bin_id', $warehouseBin->id)->exists()
            || WarehousePickTask::query()
                ->where(fn (Builder $query) => $query
                    ->where('source_bin_id', $warehouseBin->id)
                    ->orWhere('target_staging_bin_id', $warehouseBin->id))
                ->exists()
            || WarehousePickTaskAllocation::query()->where('target_staging_bin_id', $warehouseBin->id)->exists();

        if ($usedByPickWave) {
            throw $this->pickWaveInUse();
        }

        $warehouseBin->delete();

        return response()->json(null, 204);
    }

    /**
     * Record route-bound milik perusahaan lain -> 404 seragam (bukan 403), sesuai kontrak T5C1-PR1.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Scope payload FK divalidasi di `WarehouseLocationRequest` dengan 422 terlokalisasi
     * (`wms.location_hierarchy_mismatch`), bukan 403 generik, agar gudang yang tidak ada dan
     * gudang perusahaan lain menghasilkan respons yang sama (anti existence-oracle).
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensurePayloadInCompanyScope(Request $request, array $validated): void
    {
        // Intentionally empty. Payload scope ditangani FormRequest dengan 422 terlokalisasi.
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function indexLocations(WarehouseLocationRequest $request, string $modelClass): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->allowedBranchId($request);

        $query = $modelClass::query()->where('company_id', $companyId);

        if ($allowedBranchId !== null) {
            $query->whereHas('warehouse', fn (Builder $warehouse) => $warehouse->where('branch_id', $allowedBranchId));
        }

        $query->when(
            $validated['warehouse_id'] ?? null,
            fn (Builder $builder, mixed $id) => $builder->where('warehouse_id', (int) $id),
        );

        if ($modelClass !== WarehouseZone::class) {
            $query->when(
                $validated['warehouse_zone_id'] ?? null,
                fn (Builder $builder, mixed $id) => $builder->where('warehouse_zone_id', (int) $id),
            );
        }

        if ($modelClass === WarehouseBin::class) {
            $query->when(
                $validated['warehouse_rack_id'] ?? null,
                fn (Builder $builder, mixed $id) => $builder->where('warehouse_rack_id', (int) $id),
            );
            $query->when(
                $validated['barcode'] ?? null,
                fn (Builder $builder, mixed $barcode) => $builder->where('barcode', (string) $barcode),
            );
            $query->when(
                $validated['bin_type'] ?? null,
                fn (Builder $builder, mixed $binType) => $builder->where('bin_type', (string) $binType),
            );
        }

        if ($modelClass === WarehouseZone::class) {
            $query->when(
                $validated['zone_type'] ?? null,
                fn (Builder $builder, mixed $zoneType) => $builder->where('zone_type', (string) $zoneType),
            );
        }

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $query->where('is_active', (bool) $validated['is_active']);
        }

        $query->when($validated['search'] ?? null, function (Builder $builder, mixed $search) use ($modelClass): void {
            $term = '%' . addcslashes((string) $search, '%_\\') . '%';

            $builder->where(function (Builder $inner) use ($term, $modelClass): void {
                $inner->where('code', 'like', $term);

                if ($modelClass === WarehouseBin::class) {
                    $inner->orWhere('barcode', 'like', $term);

                    return;
                }

                $inner->orWhere('name', 'like', $term);
            });
        });

        $perPage = (int) ($validated['per_page'] ?? 50);

        return WarehouseLocationResource::collection(
            $query->orderBy('code')->paginate($perPage),
        )->response();
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function storeLocation(WarehouseLocationRequest $request, string $modelClass): JsonResponse
    {
        $payload = $this->preparePayload($request, $modelClass);

        $location = $modelClass::query()->create($payload);
        $location->refresh()->load($this->relationsFor($modelClass));

        return (new WarehouseLocationResource($location))->response()->setStatusCode(201);
    }

    private function showLocation(Request $request, Model $location): JsonResponse
    {
        $this->ensureRecordAccessible($request, $location);
        $location->load($this->relationsFor($location::class));

        return (new WarehouseLocationResource($location))->response();
    }

    private function updateLocation(WarehouseLocationRequest $request, Model $location): JsonResponse
    {
        $this->ensureRecordAccessible($request, $location);

        $payload = $this->preparePayload($request, $location::class, $location);
        $this->guardReparenting($location, $payload);
        $location->update($payload);
        $location->load($this->relationsFor($location::class));

        return (new WarehouseLocationResource($location))->response();
    }

    /**
     * Tolak 422 bila lokasi non-kosong dipindah gudang/zona induk: FK turunan bersifat RESTRICT
     * sehingga re-parent akan memutus hierarki data yang masih dipakai.
     *
     * @param  array<string, mixed>  $payload
     */
    private function guardReparenting(Model $location, array $payload): void
    {
        $warehouseChanged = array_key_exists('warehouse_id', $payload)
            && (int) $payload['warehouse_id'] !== (int) $location->getAttribute('warehouse_id');
        $zoneChanged = array_key_exists('warehouse_zone_id', $payload)
            && (int) $payload['warehouse_zone_id'] !== (int) $location->getAttribute('warehouse_zone_id');

        if (! $warehouseChanged && ! $zoneChanged) {
            return;
        }

        if (
            $location instanceof WarehouseZone
            && $warehouseChanged
            && (
                WarehouseRack::query()->where('warehouse_zone_id', $location->id)->exists()
                || WarehouseBin::query()->where('warehouse_zone_id', $location->id)->exists()
                || WarehousePutawayRule::query()->where('target_zone_id', $location->id)->exists()
            )
        ) {
            throw $this->locationInUse();
        }

        if (
            $location instanceof WarehouseRack
            && WarehouseBin::query()->where('warehouse_rack_id', $location->id)->exists()
        ) {
            throw $this->locationInUse();
        }

        if (
            $location instanceof WarehouseBin
            && $warehouseChanged
            && StockMovement::query()->where('warehouse_bin_id', $location->id)->exists()
        ) {
            throw $this->locationInUse();
        }

        // FK goods_receipt_items/delivery_order_items.warehouse_bin_id bersifat RESTRICT: bin yang
        // masih dirujuk baris dokumen draft tidak boleh dipindah gudang.
        if (
            $location instanceof WarehouseBin
            && $warehouseChanged
            && (
                GoodsReceiptItem::query()->where('warehouse_bin_id', $location->id)->exists()
                || DeliveryOrderItem::query()->where('warehouse_bin_id', $location->id)->exists()
            )
        ) {
            throw ApiErrorException::translated(
                422,
                'wms.bin_has_stock_documents',
                'wms_api.bin_has_stock_documents',
            );
        }

        // FK wave/tugas picking memakai RESTRICT: bin yang dirujuk wave/tugas tidak boleh dipindah
        // gudang (cermin `binDestroy()`), tolak 422 in-use alih-alih data hierarki jadi tidak konsisten.
        if (
            $location instanceof WarehouseBin
            && $warehouseChanged
            && (
                WarehousePickWave::query()->where('staging_bin_id', $location->id)->exists()
                || WarehousePickTask::query()
                    ->where(fn (Builder $query) => $query
                        ->where('source_bin_id', $location->id)
                        ->orWhere('target_staging_bin_id', $location->id))
                    ->exists()
            )
        ) {
            throw $this->pickWaveInUse();
        }
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return array<string, mixed>
     */
    private function preparePayload(WarehouseLocationRequest $request, string $modelClass, ?Model $current = null): array
    {
        $data = $request->validated();

        $warehouseId = (int) ($data['warehouse_id'] ?? $current?->getAttribute('warehouse_id'));
        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'company_id', 'branch_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $this->ensureWarehouseAccessible($request, $warehouse);

        $companyId = $this->warehouseCompanyId((int) $warehouse->getKey()) ?? $this->activeCompanyId($request);
        $data['company_id'] = $companyId;

        if ($modelClass !== WarehouseZone::class) {
            $zoneId = (int) ($data['warehouse_zone_id'] ?? $current?->getAttribute('warehouse_zone_id'));
            $zone = WarehouseZone::query()->whereKey($zoneId)->first(['id', 'company_id', 'warehouse_id']);

            if ($zone === null) {
                throw new NotFoundHttpException;
            }

            if ((int) $zone->warehouse_id !== $warehouseId || (int) $zone->company_id !== $companyId) {
                throw $this->hierarchyMismatch('warehouse_zone_id');
            }
        }

        if ($modelClass === WarehouseBin::class) {
            $rackId = array_key_exists('warehouse_rack_id', $data)
                ? $data['warehouse_rack_id']
                : $current?->getAttribute('warehouse_rack_id');

            if ($rackId !== null) {
                $rack = WarehouseRack::query()->whereKey((int) $rackId)->first([
                    'id',
                    'company_id',
                    'warehouse_id',
                    'warehouse_zone_id',
                ]);

                if ($rack === null) {
                    throw new NotFoundHttpException;
                }

                $zoneId = (int) ($data['warehouse_zone_id'] ?? $current?->getAttribute('warehouse_zone_id'));

                if (
                    (int) $rack->warehouse_id !== $warehouseId
                    || (int) $rack->warehouse_zone_id !== $zoneId
                    || (int) $rack->company_id !== $companyId
                ) {
                    throw $this->hierarchyMismatch('warehouse_rack_id');
                }
            }
        }

        $this->formatDecimals($data);

        return $data;
    }

    private function ensureRecordAccessible(Request $request, Model $record): void
    {
        if ((int) $record->getAttribute('company_id') !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }

        $warehouse = Warehouse::query()->whereKey($record->getAttribute('warehouse_id'))->first(['id', 'company_id', 'branch_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $this->ensureWarehouseAccessible($request, $warehouse);
    }

    private function ensureWarehouseAccessible(Request $request, Warehouse $warehouse): void
    {
        $allowedBranchId = $this->allowedBranchId($request);

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }

        $warehouseCompanyId = $this->warehouseCompanyId((int) $warehouse->getKey());

        if ($warehouseCompanyId !== null && $warehouseCompanyId !== $this->activeCompanyId($request)) {
            throw $this->hierarchyMismatch('warehouse_id');
        }
    }

    private function allowedBranchId(Request $request): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeCompanyId($request),
        );
    }

    private function hierarchyMismatch(string $field): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'wms.location_hierarchy_mismatch',
            'wms.location_hierarchy_mismatch',
            ['field' => $field],
        );
    }

    private function locationInUse(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'wms.location_in_use', 'wms.location_in_use');
    }

    private function pickWaveInUse(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'wms.pick_wave_in_use', 'wms_api.pick_wave_in_use');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function formatDecimals(array &$data): void
    {
        foreach (['max_weight_kg' => 2, 'max_volume_m3' => 4, 'max_units' => 4] as $field => $scale) {
            if (! array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
                continue;
            }

            $data[$field] = bcadd((string) $data[$field], '0', $scale);
        }
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    private function relationsFor(string $modelClass): array
    {
        return match ($modelClass) {
            WarehouseZone::class => ['warehouse'],
            WarehouseRack::class => ['warehouse', 'zone'],
            default => ['warehouse', 'zone', 'rack'],
        };
    }
}
