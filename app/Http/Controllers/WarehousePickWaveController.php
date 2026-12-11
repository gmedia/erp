<?php

namespace App\Http\Controllers;

use App\Actions\Wms\CancelWarehousePickWaveAction;
use App\Actions\Wms\ConfirmWarehousePickSortationAction;
use App\Actions\Wms\ConfirmWarehousePickTaskAction;
use App\Actions\Wms\CreateWarehousePickWaveAction;
use App\Actions\Wms\ReleaseWarehousePickWaveAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Wms\WarehousePickWaveRequest;
use App\Http\Resources\Wms\WarehousePickListResource;
use App\Http\Resources\Wms\WarehousePickTaskResource;
use App\Http\Resources\Wms\WarehousePickWaveResource;
use App\Models\DeliveryOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Wave picking (T5C1-PR4, #1317): rencana, rilis, konfirmasi picking, dan pembatalan.
 *
 * Semua query dikunci ke perusahaan aktif dan cabang gudang yang boleh diakses user.
 * Record lintas perusahaan/cabang -> 404 (anti-IDOR); payload lintas gudang -> 422.
 */
class WarehousePickWaveController extends Controller
{
    use ResolvesCompanyScope;

    public function __construct(
        private readonly CreateWarehousePickWaveAction $createWave,
        private readonly ReleaseWarehousePickWaveAction $releaseWave,
        private readonly ConfirmWarehousePickTaskAction $confirmPick,
        private readonly ConfirmWarehousePickSortationAction $confirmSortation,
        private readonly CancelWarehousePickWaveAction $cancelWave,
    ) {}

    public function index(WarehousePickWaveRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $query = WarehousePickWave::query()
            ->where('company_id', $this->activeCompanyId($request))
            ->with(['warehouse', 'stagingBin', 'creator', 'releaser'])
            ->withCount('tasks');

        $allowedBranchId = $this->allowedBranchId($request);

        if ($allowedBranchId !== null) {
            $query->whereHas('warehouse', fn (Builder $warehouse) => $warehouse->where('branch_id', $allowedBranchId));
        }

        $query->when(
            $validated['warehouse_id'] ?? null,
            fn (Builder $builder, mixed $id) => $builder->where('warehouse_id', (int) $id),
        );
        $query->when(
            $validated['status'] ?? null,
            fn (Builder $builder, mixed $status) => $builder->where('status', (string) $status),
        );
        $query->when(
            $validated['picking_mode'] ?? null,
            fn (Builder $builder, mixed $mode) => $builder->where('picking_mode', (string) $mode),
        );
        $query->when(
            $validated['search'] ?? null,
            fn (Builder $builder, mixed $search) => $builder->where('wave_number', 'like', '%' . addcslashes((string) $search, '%_\\') . '%'),
        );

        $perPage = (int) ($validated['per_page'] ?? 50);

        return WarehousePickWaveResource::collection(
            $query->orderByDesc('id')->paginate($perPage),
        )->response();
    }

    public function store(WarehousePickWaveRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $wave = $this->createWave->execute(
            [
                'warehouse_id' => (int) $validated['warehouse_id'],
                'picking_mode' => $validated['picking_mode'] ?? WarehousePickWave::PICKING_MODE_WAVE,
                'staging_bin_id' => isset($validated['staging_bin_id']) ? (int) $validated['staging_bin_id'] : null,
                'delivery_order_ids' => array_map('intval', $validated['delivery_order_ids']),
            ],
            $this->currentUser(),
            $this->activeCompanyId($request),
        );

        return (new WarehousePickWaveResource($this->loadWave($wave)))->response()->setStatusCode(201);
    }

    public function show(WarehousePickWaveRequest $request, WarehousePickWave $warehousePickWave): JsonResponse
    {
        return (new WarehousePickWaveResource($this->loadWave($warehousePickWave)))->response();
    }

    public function eligibleDeliveryOrders(WarehousePickWaveRequest $request): JsonResponse
    {
        $warehouseId = (int) $request->validated()['warehouse_id'];
        $companyId = $this->activeCompanyId($request);
        $warehouse = Warehouse::query()
            ->whereKey($warehouseId)
            ->first(['id', 'branch_id', 'company_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $warehouseCompanyId = $warehouse->company_id !== null
            ? (int) $warehouse->company_id
            : WarehousePickWave::companyIdFromWarehouse($warehouseId);

        $allowedBranchId = $this->allowedBranchId($request);

        if (($warehouseCompanyId !== null && $warehouseCompanyId !== $companyId)
            || ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId)) {
            throw new NotFoundHttpException;
        }

        $assignedItemIds = WarehousePickTask::query()
            ->whereNotNull('delivery_order_item_id')
            ->where('status', '!=', WarehousePickTask::STATUS_CANCELLED)
            ->whereHas('wave', fn (Builder $query) => $query->whereIn('status', WarehousePickWave::ACTIVE_STATUSES))
            ->pluck('delivery_order_item_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $assignedAllocationItemIds = WarehousePickTaskAllocation::query()
            ->whereNotNull('delivery_order_item_id')
            ->where('status', '!=', WarehousePickTaskAllocation::STATUS_CANCELLED)
            ->whereHas(
                'task.wave',
                fn (Builder $query) => $query->whereIn('status', WarehousePickWave::ACTIVE_STATUSES),
            )
            ->pluck('delivery_order_item_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $excludedItemIds = array_values(array_unique([...$assignedItemIds, ...$assignedAllocationItemIds]));

        $orders = DeliveryOrder::query();

        // DO draft legacy tanpa `company_id` dianggap milik perusahaan default (CompanyQueryScope),
        // selaras filter daftar; bukan hanya `where company_id = aktif`.
        CompanyQueryScope::apply($orders, $companyId);

        $orders = $orders
            ->where('warehouse_id', $warehouseId)
            ->where('status', DeliveryOrder::STATUS_DRAFT)
            ->whereHas('items', function (Builder $query) use ($excludedItemIds): void {
                // `quantity_ordered` = baris SO penuh dan `quantity_delivered` = kirim DO ini, jadi
                // keduanya bukan "sisa". Kelayakan = ada baris yang belum ditugaskan ke wave aktif.
                if ($excludedItemIds !== []) {
                    $query->whereNotIn('id', $excludedItemIds);
                }
            })
            ->with(['customer:id,name'])
            ->withCount('items')
            ->orderBy('delivery_date')
            ->orderBy('id')
            ->limit(200)
            ->get();

        return response()->json([
            'data' => $orders->map(fn (DeliveryOrder $order): array => [
                'id' => $order->id,
                'ulid' => $order->ulid,
                'delivery_number' => $order->delivery_number,
                'delivery_date' => $order->delivery_date->toDateString(),
                'customer_name' => $order->customer?->name,
                'item_count' => (int) $order->items_count,
            ])->values(),
        ]);
    }

    public function pickList(WarehousePickWaveRequest $request, WarehousePickWave $warehousePickWave): JsonResponse
    {
        $wave = $warehousePickWave->load([
            'warehouse',
            'stagingBin',
            'tasks' => fn ($query) => $query->orderBy('pick_sequence')->orderBy('id'),
            'tasks.product',
            'tasks.lot',
            'tasks.sourceBin.zone',
            'tasks.sourceBin.rack',
            'tasks.allocations.deliveryOrder',
            'tasks.allocations.targetStagingBin',
        ]);

        return (new WarehousePickListResource($wave))->response();
    }

    public function confirmSortation(WarehousePickWaveRequest $request, WarehousePickWave $warehousePickWave): JsonResponse
    {
        $wave = $this->confirmSortation->execute(
            $warehousePickWave,
            $request->validated(),
            $this->currentUser(),
        );

        return (new WarehousePickWaveResource($wave))->response();
    }

    public function release(WarehousePickWaveRequest $request, WarehousePickWave $warehousePickWave): JsonResponse
    {
        $wave = $this->releaseWave->execute($warehousePickWave, $this->currentUser());

        return (new WarehousePickWaveResource($wave))->response();
    }

    public function cancel(WarehousePickWaveRequest $request, WarehousePickWave $warehousePickWave): JsonResponse
    {
        $wave = $this->cancelWave->execute($warehousePickWave);

        return (new WarehousePickWaveResource($wave))->response();
    }

    public function confirmPick(
        WarehousePickWaveRequest $request,
        WarehousePickWave $warehousePickWave,
        WarehousePickTask $warehousePickTask,
    ): JsonResponse {
        $result = $this->confirmPick->execute(
            $warehousePickWave,
            $warehousePickTask,
            $request->validated(),
            $this->currentUser(),
        );

        return response()->json([
            'data' => [
                'wave' => (new WarehousePickWaveResource($result['wave']))->resolve(),
                'task' => (new WarehousePickTaskResource($result['task']))->resolve(),
            ],
        ]);
    }

    /**
     * Record route-bound milik perusahaan lain -> 404 SEBELUM FormRequest divalidasi, termasuk
     * `confirm-pick` dengan body kosong: jangan pernah membocorkan 422 lintas perusahaan.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Scope payload FK divalidasi di `WarehousePickWaveRequest` dengan 422 terlokalisasi
     * (`wms.pick_wave_scope_mismatch`), bukan 403 generik, agar gudang yang tidak ada dan
     * gudang perusahaan lain menghasilkan respons yang sama (anti existence-oracle).
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensurePayloadInCompanyScope(Request $request, array $validated): void
    {
        // Intentionally empty. Payload scope ditangani FormRequest dengan 422 terlokalisasi.
    }

    private function loadWave(WarehousePickWave $wave): WarehousePickWave
    {
        return $wave->load([
            'warehouse',
            'stagingBin',
            'creator',
            'releaser',
            'tasks' => fn ($query) => $query->orderBy('pick_sequence')->orderBy('id'),
            'tasks.product',
            'tasks.lot',
            'tasks.sourceBin',
            'tasks.targetStagingBin',
            'tasks.pickedBy',
            'tasks.allocations.deliveryOrder',
            'tasks.allocations.targetStagingBin',
        ]);
    }

    private function currentUser(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $user;
    }

    private function allowedBranchId(Request $request): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeCompanyId($request),
        );
    }
}
