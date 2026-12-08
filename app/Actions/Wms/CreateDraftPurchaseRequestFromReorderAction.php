<?php

namespace App\Actions\Wms;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\PurchaseRequests\SyncPurchaseRequestItemsAction;
use App\Exceptions\ApiErrorException;
use App\Models\Employee;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Models\WarehouseReorderPoint;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Membuat draf PurchaseRequest dari titik pemesanan ulang dalam satu klik (T2B-PR5, #1000).
 *
 * - Semua ULID dimuat dalam satu transaksi dan dikunci (`lockForUpdate`) berurutan `id`.
 * - ULID di luar cabang yang diizinkan atau tidak ditemukan -> 404 seragam (tidak membocorkan eksistensi).
 * - Seluruh titik harus aktif, satu cabang, dan produknya punya satuan.
 * - Kuantitas: override `quantity` bila dikirim; selain itu `suggested_reorder_qty` (ATP), fallback `reorder_qty`.
 */
class CreateDraftPurchaseRequestFromReorderAction
{
    private const DOCUMENT_TYPE = 'purchase_request';

    private const DEFAULT_PREFIX = 'PR';

    private const DEFAULT_PRIORITY = 'normal';

    /** Kuantitas minimum satu baris PR (purchase_request_items.quantity = decimal(15, 2)). */
    private const MIN_QUANTITY = '0.01';

    public function __construct(
        private readonly BranchScopeResolver $branchScope,
        private readonly CheckReorderPointsAction $checker,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly SyncPurchaseRequestItemsAction $syncItems,
    ) {}

    /**
     * @param  list<array{reorder_point_ulid: string, quantity?: string|int|float|null}>  $lines
     */
    public function execute(
        User $user,
        array $lines,
        ?int $departmentId = null,
        string $priority = self::DEFAULT_PRIORITY,
        ?string $notes = null,
        ?int $companyId = null,
    ): PurchaseRequest {
        return TransactionRetrier::run(function () use ($user, $lines, $departmentId, $priority, $notes, $companyId): PurchaseRequest {
            $today = Carbon::today();
            $points = $this->lockPoints($user, $lines, $companyId);
            $branchId = (int) $points->first()->branch_id;

            $this->assertAllActive($points);
            $this->assertSingleBranch($points);
            $this->assertProductsHaveUnit($points);

            $evaluated = $this->checker->evaluatePoints($points);
            $overrides = $this->overridesByPointId($lines, $points);
            $items = $this->aggregateItemsByProduct($points, $evaluated, $overrides);

            $purchaseRequest = PurchaseRequest::query()->create([
                'branch_id' => $branchId,
                'department_id' => $departmentId,
                'requested_by' => $this->requesterEmployeeId($user),
                'request_date' => $today,
                'required_date' => $today->copy()->addDays((int) $points->max('lead_time_days')),
                'priority' => $priority,
                'status' => PurchaseRequest::STATUS_DRAFT,
                'notes' => $this->requestNote($points, $notes),
                'created_by' => $user->id,
            ]);

            $purchaseRequest->update([
                'pr_number' => $this->numbers->execute(
                    documentType: self::DOCUMENT_TYPE,
                    prefix: self::DEFAULT_PREFIX,
                    branchId: $branchId,
                    date: $today,
                    companyId: $points->first()->company_id,
                    existingModel: PurchaseRequest::class,
                    numberColumn: 'pr_number',
                ),
            ]);

            $this->syncItems->execute($purchaseRequest, $items);

            return $purchaseRequest->load([
                'branch',
                'department',
                'requester',
                'approver',
                'creator',
                'items.product',
                'items.unit',
            ]);
        }, 'concurrency.conflict');
    }

    /**
     * @param  list<array{reorder_point_ulid: string, quantity?: string|int|float|null}>  $lines
     * @return Collection<int, WarehouseReorderPoint>
     *
     * @throws ModelNotFoundException
     */
    private function lockPoints(User $user, array $lines, ?int $companyId = null): Collection
    {
        $ulids = collect($lines)->pluck('reorder_point_ulid')->map(fn (string $ulid): string => strtolower($ulid))->unique()->values();

        if ($ulids->isEmpty()) {
            throw (new ModelNotFoundException)->setModel(WarehouseReorderPoint::class);
        }

        $allowedBranchId = $this->branchScope->resolve($user, null);

        $query = WarehouseReorderPoint::query()
            ->with(['product', 'warehouse', 'preferredSupplier'])
            ->whereIn('ulid', $ulids->all())
            ->orderBy('id')
            ->lockForUpdate();

        if ($allowedBranchId !== null) {
            $query->where('branch_id', $allowedBranchId);
        }

        // Titik milik perusahaan lain tidak ditemukan -> 404 seragam (T4D-PR3b, #1121).
        CompanyQueryScope::apply($query, $companyId);

        $points = $query->get();

        if ($points->count() !== $ulids->count()) {
            throw (new ModelNotFoundException)->setModel(WarehouseReorderPoint::class);
        }

        return $points;
    }

    /**
     * @param  Collection<int, WarehouseReorderPoint>  $points
     */
    private function assertAllActive(Collection $points): void
    {
        if ($points->contains(fn (WarehouseReorderPoint $point): bool => ! $point->is_active)) {
            throw ApiErrorException::translated(422, 'wms.reorder_point_inactive', 'wms.reorder_point_inactive');
        }
    }

    /**
     * @param  Collection<int, WarehouseReorderPoint>  $points
     */
    private function assertSingleBranch(Collection $points): void
    {
        if ($points->pluck('branch_id')->unique()->count() > 1) {
            throw ApiErrorException::translated(422, 'wms.reorder_mixed_branches', 'wms.reorder_mixed_branches');
        }
    }

    /**
     * @param  Collection<int, WarehouseReorderPoint>  $points
     */
    private function assertProductsHaveUnit(Collection $points): void
    {
        $missing = $points->contains(fn (WarehouseReorderPoint $point): bool => ! $point->product->unit_id);

        if ($missing) {
            throw ApiErrorException::translated(422, 'wms.reorder_product_unit_missing', 'wms.reorder_product_unit_missing');
        }
    }

    /**
     * @param  list<array{reorder_point_ulid: string, quantity?: string|int|float|null}>  $lines
     * @param  Collection<int, WarehouseReorderPoint>  $points
     * @return array<int, string> kuantitas override per id titik (hanya bila dikirim > 0)
     */
    private function overridesByPointId(array $lines, Collection $points): array
    {
        $idByUlid = $points->mapWithKeys(fn (WarehouseReorderPoint $point): array => [strtolower((string) $point->ulid) => (int) $point->id]);
        $overrides = [];

        foreach ($lines as $line) {
            $quantity = $line['quantity'] ?? null;

            if ($quantity === null || $quantity === '') {
                continue;
            }

            $overrides[$idByUlid[strtolower($line['reorder_point_ulid'])]] = (string) $quantity;
        }

        return $overrides;
    }

    /**
     * Satu item PR per product_id unik (unique purchase_request_id+product_id). Kuantitas dijumlahkan
     * dengan bcmath, catatan non-kosong digabung. Gudang berbeda untuk produk sama menjadi satu baris.
     *
     * @param  Collection<int, WarehouseReorderPoint>  $points
     * @param  Collection<int, array<string, mixed>>  $evaluated
     * @param  array<int, string>  $overrides
     * @return list<array{product_id: int, unit_id: int, quantity: string, estimated_unit_price: mixed, notes: string}>
     */
    private function aggregateItemsByProduct(Collection $points, Collection $evaluated, array $overrides): array
    {
        $grouped = $points->groupBy(fn (WarehouseReorderPoint $point): int => (int) $point->product_id);

        return $grouped->map(function (Collection $group) use ($evaluated, $overrides): array {
            /** @var WarehouseReorderPoint $first */
            $first = $group->first();

            $quantity = $group->reduce(
                fn (string $carry, WarehouseReorderPoint $point): string => bcadd(
                    $carry,
                    isset($overrides[$point->id])
                        ? $this->clampMinimum($overrides[$point->id])
                        : $this->suggestedQuantity($point, $evaluated->get($point->id)),
                    4,
                ),
                '0',
            );

            $notes = $group->map(fn (WarehouseReorderPoint $point): string => $this->itemNote($point))
                ->filter(fn (string $note): bool => $note !== '')
                ->unique()
                ->values()
                ->all();

            return [
                'product_id' => (int) $first->product_id,
                'unit_id' => (int) $first->product->unit_id,
                'quantity' => $quantity,
                'estimated_unit_price' => $first->product->cost,
                'notes' => implode('; ', $notes),
            ];
        })->values()->all();
    }

    /**
     * @param  array<string, mixed>|null  $row  hasil CheckReorderPointsAction::evaluatePoints
     */
    private function suggestedQuantity(WarehouseReorderPoint $point, ?array $row): string
    {
        $suggested = $row['suggested_reorder_qty'] ?? null;

        if ($suggested !== null && bccomp((string) $suggested, '0', 4) > 0) {
            return $this->clampMinimum((string) $suggested);
        }

        return $this->clampMinimum((string) $point->reorder_qty);
    }

    /**
     * Kuantitas di bawah MIN_QUANTITY (mis. 0.0010) akan tersimpan 0.00 di decimal(15,2); di-clamp ke minimum.
     */
    private function clampMinimum(string $quantity): string
    {
        return bccomp($quantity, self::MIN_QUANTITY, 4) >= 0 ? $quantity : self::MIN_QUANTITY;
    }

    private function requesterEmployeeId(User $user): ?int
    {
        return Employee::query()->where('user_id', $user->id)->value('id');
    }

    /**
     * @param  Collection<int, WarehouseReorderPoint>  $points
     */
    private function requestNote(Collection $points, ?string $notes): string
    {
        $warehouseNames = $points->map(fn (WarehouseReorderPoint $point): string => (string) $point->warehouse?->name)
            ->filter()
            ->unique()
            ->implode(', ');

        $base = 'Draf dibuat dari titik pemesanan ulang gudang: ' . $warehouseNames . '.';

        return trim($base . ($notes !== null && $notes !== '' ? ' ' . $notes : ''));
    }

    private function itemNote(WarehouseReorderPoint $point): string
    {
        $note = 'Gudang: ' . (string) $point->warehouse?->name;

        if ($point->preferred_supplier_id !== null) {
            $note .= '. Pemasok preferensi: ' . (string) $point->preferredSupplier?->name;
        }

        return $note;
    }
}
