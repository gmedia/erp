<?php

namespace App\Actions\Wms;

use App\Actions\Wms\Concerns\ConfirmsWarehousePickTasks;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Exceptions\WmsOfflineStockConflictException;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Models\WmsOfflineScanOperation;
use App\Models\WmsPickReservation;
use App\Services\StockPostingService;
use App\Services\Wms\WmsOfflineStockCalculator;
use App\Services\Wms\WmsPickReservationService;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mesin idempoten pemindaian RF WMS offline (Track 7C PR2, #1587).
 *
 * - Idempoten per `(company_id, client_operation_id)`: replay mengembalikan snapshot
 *   `response_payload` tanpa movement/reservasi kedua.
 * - Stok & reservasi otoritatif server: bin/lot dikunci `lockForUpdate()`, reservasi picking
 *   milik pemindai dianggap tersedia, reservasi wave lain mengurangi ketersediaan.
 * - Konflik stok fisik mengembalikan hasil 409 `wms.offline_stock_conflict` dengan kandidat
 *   bin/lot alternatif berurutan FEFO/FIFO; resolusi `use_alternate`/`partial_pick` dapat
 *   dikirim ulang dengan `client_operation_id` baru dan/atau `supersedes_operation_id`.
 * - Unit cost/COGS tidak pernah diambil dari payload klien; movement dinilai melalui
 *   `StockPostingService::rebuildBalances()` (moving average).
 */
class ExecuteWmsOfflineScanAction
{
    use ConfirmsWarehousePickTasks;

    private const SCALE = 4;

    private const ZERO = '0.0000';

    private const MOVEMENT_OFFLINE_PICK = 'wms_offline_pick';

    private const MOVEMENT_OFFLINE_PUTAWAY = 'wms_offline_putaway';

    private const MOVEMENT_OFFLINE_BIN_TRANSFER_OUT = 'wms_offline_bin_transfer_out';

    private const MOVEMENT_OFFLINE_BIN_TRANSFER_IN = 'wms_offline_bin_transfer_in';

    private const MOVEMENT_OFFLINE_CYCLE_COUNT = 'wms_offline_cycle_count';

    public function __construct(
        private readonly WmsOfflineStockCalculator $calculator,
        private readonly WmsPickReservationService $reservations,
        private readonly StockPostingService $stockPosting,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *     status: string,
     *     http_status: int,
     *     idempotent_replay: bool,
     *     payload?: array<string, mixed>,
     *     message?: string,
     *     error_code?: string,
     *     details?: array<string, mixed>
     * }
     */
    public function execute(array $data, User $user, int $companyId, ?int $allowedBranchId): array
    {
        $clientOperationId = trim((string) ($data['client_operation_id'] ?? ''));

        if ($clientOperationId === '') {
            throw ValidationException::withMessages([
                'client_operation_id' => __('wms_offline.client_operation_id_required'),
            ]);
        }

        try {
            return TransactionRetrier::run(
                fn (): array => $this->executeInTransaction(
                    $data,
                    $user,
                    $companyId,
                    $allowedBranchId,
                    $clientOperationId,
                ),
                'concurrency.conflict',
            );
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findExistingOperation($companyId, $clientOperationId);

            if ($existing !== null) {
                $this->assertOperationPermission($user, (string) $existing->operation_type);

                return $this->replayResult($existing, $companyId, $allowedBranchId);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *     status: string,
     *     http_status: int,
     *     idempotent_replay: bool,
     *     payload?: array<string, mixed>,
     *     message?: string,
     *     error_code?: string,
     *     details?: array<string, mixed>
     * }
     */
    private function executeInTransaction(
        array $data,
        User $user,
        int $companyId,
        ?int $allowedBranchId,
        string $clientOperationId,
    ): array {
        $existing = WmsOfflineScanOperation::query()
            ->where('company_id', $companyId)
            ->where('client_operation_id', $clientOperationId)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $this->assertOperationPermission($user, (string) $existing->operation_type);

            return $this->replayResult($existing, $companyId, $allowedBranchId);
        }

        $supersedesClientId = null;

        if ($this->hasValue($data['supersedes_operation_id'] ?? null)) {
            $superseded = $this->findSupersededOperation(
                $companyId,
                (string) $data['supersedes_operation_id'],
            );

            if ($superseded === null) {
                throw ValidationException::withMessages([
                    'supersedes_operation_id' => __('wms_offline.superseded_not_found'),
                ]);
            }

            $this->assertOperationWarehouseAccessible($superseded, $companyId, $allowedBranchId);
            $supersedesClientId = $superseded->client_operation_id;
            $data = $this->inheritSuperseded($data, $superseded);
        }

        [
            $operationType,
            $warehouseId,
            $warehouseBinId,
            $productId,
            $productLotId,
            $requestedQty,
        ] = $this->requiredFields($data);

        $this->assertOperationPermission($user, $operationType);

        $resolutionStrategy = $this->resolutionStrategy($data);
        $alternateBinId = $this->optionalPositiveInt(
            $data['alternate_warehouse_bin_id'] ?? null,
            'alternate_warehouse_bin_id',
        );
        $alternateLotId = $this->optionalPositiveInt(
            $data['alternate_product_lot_id'] ?? null,
            'alternate_product_lot_id',
        );

        if ($resolutionStrategy === WmsOfflineScanOperation::RESOLUTION_USE_ALTERNATE
            && $alternateBinId === null
            && $alternateLotId === null) {
            throw ValidationException::withMessages([
                'resolution_strategy' => __('wms_offline.alternate_required'),
            ]);
        }

        $scannedAt = $this->scannedAt($data);
        $scannedBarcode = $this->nullableString($data['scanned_barcode'] ?? null);

        $warehouse = $this->resolveWarehouse($warehouseId, $companyId, $allowedBranchId);
        $product = $this->resolveProduct($productId, $companyId, $allowedBranchId);
        $isPutaway = $operationType === WmsOfflineScanOperation::OPERATION_PUTAWAY;
        $requestedBin = $this->resolveBin($warehouseBinId, $warehouse, $companyId, $isPutaway);
        $requestedLot = $this->resolveLot($product, $warehouse, $companyId, $productLotId);

        $effectiveBin = $requestedBin;
        $effectiveLot = $requestedLot;
        $destinationBin = null;
        $destinationLot = null;

        if ($operationType === WmsOfflineScanOperation::OPERATION_BIN_TRANSFER) {
            if ($alternateBinId === null) {
                throw ValidationException::withMessages([
                    'alternate_warehouse_bin_id' => __('wms_offline.destination_bin_required'),
                ]);
            }

            $destinationBin = $this->resolveBin($alternateBinId, $warehouse, $companyId, false);
            // Produk bertingkat lot selalu membawa lot yang diminta (resolveLot menolak lot kosong), sehingga
            // lot tujuan tidak pernah null bila pelacakan aktif.
            $destinationLot = $alternateLotId !== null
                ? $this->resolveLotById($product, $warehouse, $companyId, $alternateLotId)
                : $requestedLot;
        } elseif ($resolutionStrategy === WmsOfflineScanOperation::RESOLUTION_USE_ALTERNATE) {
            if ($alternateBinId !== null) {
                $effectiveBin = $this->resolveBin($alternateBinId, $warehouse, $companyId, false);
            }

            if ($alternateLotId !== null) {
                $effectiveLot = $this->resolveLotById($product, $warehouse, $companyId, $alternateLotId);
            }
        }

        [$task, $reservation] = $this->resolveTarget(
            $data,
            $companyId,
            $warehouse,
            $product,
            $requestedBin,
            $requestedLot,
        );

        $lockedWave = null;

        if ($task !== null) {
            $lockedWave = WarehousePickWave::query()
                ->whereKey($task->warehouse_pick_wave_id)
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if ($lockedWave === null || (int) $lockedWave->warehouse_id !== (int) $warehouse->id) {
                throw $this->scopeMismatch('pick_task_id');
            }

            $task = WarehousePickTask::query()
                ->whereKey($task->id)
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if ($task === null) {
                throw $this->scopeMismatch('pick_task_id');
            }
        }

        if ($reservation !== null) {
            $reservation = WmsPickReservation::query()
                ->whereKey($reservation->id)
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if ($reservation === null) {
                throw $this->scopeMismatch('reservation_id');
            }
        }

        $reservationRows = $this->calculator->activeReservationRows(
            $companyId,
            (int) $warehouse->id,
            (int) $product->id,
            lock: true,
        );

        $binIds = array_values(array_unique(array_filter([
            (int) $requestedBin->id,
            (int) $effectiveBin->id,
            $destinationBin !== null ? (int) $destinationBin->id : null,
        ])));
        $lockedBins = WarehouseBin::query()
            ->whereIn('id', $binIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        /** @var WarehouseBin $requestedBin */
        $requestedBin = $lockedBins->get($requestedBin->id) ?? $requestedBin;
        /** @var WarehouseBin $effectiveBin */
        $effectiveBin = $lockedBins->get($effectiveBin->id) ?? $effectiveBin;

        if ($destinationBin !== null) {
            /** @var WarehouseBin $destinationBin */
            $destinationBin = $lockedBins->get($destinationBin->id) ?? $destinationBin;
        }

        $lotIds = array_values(array_unique(array_filter([
            $requestedLot !== null ? (int) $requestedLot->id : null,
            $effectiveLot !== null ? (int) $effectiveLot->id : null,
            $destinationLot !== null ? (int) $destinationLot->id : null,
        ])));
        $lockedLots = $lotIds === []
            ? collect()
            : ProductLot::query()
                ->whereIn('id', $lotIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        if ($requestedLot !== null) {
            /** @var ProductLot $requestedLot */
            $requestedLot = $lockedLots->get($requestedLot->id) ?? $requestedLot;
        }

        if ($effectiveLot !== null) {
            /** @var ProductLot $effectiveLot */
            $effectiveLot = $lockedLots->get($effectiveLot->id) ?? $effectiveLot;
        }

        if ($destinationLot !== null) {
            /** @var ProductLot $destinationLot */
            $destinationLot = $lockedLots->get($destinationLot->id) ?? $destinationLot;
        }

        StockMovement::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->whereIn('warehouse_bin_id', $binIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if ($operationType === WmsOfflineScanOperation::OPERATION_PICK && $task !== null) {
            $this->assertPickTaskReady($task, $lockedWave, $requestedQty);
        }

        $physical = $this->calculator->physicalQuantity(
            (int) $warehouse->id,
            (int) $product->id,
            (int) $effectiveBin->id,
            $effectiveLot?->id,
        );
        $ownReservation = $reservation !== null && $reservation->isActive() ? $reservation : null;
        $available = $this->calculator->availableQuantity(
            $physical,
            $reservationRows,
            (int) $effectiveBin->id,
            $effectiveLot?->id,
            $ownReservation?->id,
        );

        $appliedQty = $requestedQty;
        $requiresStock = in_array($operationType, [
            WmsOfflineScanOperation::OPERATION_PICK,
            WmsOfflineScanOperation::OPERATION_BIN_TRANSFER,
            WmsOfflineScanOperation::OPERATION_CYCLE_COUNT,
        ], true);

        if ($requiresStock && bccomp($available, $requestedQty, self::SCALE) < 0) {
            $partialAllowed = $operationType === WmsOfflineScanOperation::OPERATION_PICK
                && $resolutionStrategy === WmsOfflineScanOperation::RESOLUTION_PARTIAL_PICK
                && bccomp($available, self::ZERO, self::SCALE) > 0;

            if ($partialAllowed) {
                $appliedQty = $available;
            } else {
                return $this->conflictResult(
                    $data,
                    $user,
                    $companyId,
                    $clientOperationId,
                    $operationType,
                    $warehouse,
                    $effectiveBin,
                    $effectiveLot,
                    $product,
                    $task,
                    $reservation,
                    $requestedQty,
                    $available,
                    $reservationRows,
                    $resolutionStrategy,
                    $supersedesClientId,
                    $scannedBarcode,
                    $scannedAt,
                );
            }
        }

        $operation = WmsOfflineScanOperation::query()->create([
            'company_id' => $companyId,
            'branch_id' => (int) $warehouse->branch_id,
            'warehouse_id' => (int) $warehouse->id,
            'client_operation_id' => $clientOperationId,
            'operation_type' => $operationType,
            'target_ulid' => $this->canonicalTargetUlid($data, $task),
            'pick_task_id' => $task?->id,
            'reservation_id' => $reservation?->id,
            'warehouse_bin_id' => (int) $effectiveBin->id,
            'product_id' => (int) $product->id,
            'product_lot_id' => $effectiveLot?->id,
            'quantity' => $requestedQty,
            'applied_quantity' => $appliedQty,
            'scanned_barcode' => $scannedBarcode,
            'scanned_at' => $scannedAt,
            'status' => WmsOfflineScanOperation::STATUS_APPLIED,
            'resolution_strategy' => $resolutionStrategy,
            'supersedes_operation_id' => $supersedesClientId,
            'performed_by' => (int) $user->id,
            'response_payload' => null,
        ]);

        /** @var list<StockMovement> $movements */
        $movements = [];

        if ($operationType === WmsOfflineScanOperation::OPERATION_PICK) {
            $movements[] = $this->postOutboundMovement(
                $operation,
                $product,
                $warehouse,
                $effectiveBin,
                $effectiveLot,
                $appliedQty,
                $scannedAt,
                $user,
                self::MOVEMENT_OFFLINE_PICK,
            );

            $usedAlternate = $resolutionStrategy === WmsOfflineScanOperation::RESOLUTION_USE_ALTERNATE
                && (
                    (int) $effectiveBin->id !== (int) $requestedBin->id
                    || $effectiveLot?->id !== $requestedLot?->id
                );

            if ($reservation !== null) {
                $reservation = $usedAlternate
                    ? $this->reservations->releaseReservation($reservation)
                    : $this->reservations->consumeReservation($reservation, $appliedQty);
            }

            if ($task !== null) {
                $taskRequested = $this->decimal($task->requested_qty);
                $isFull = bccomp($appliedQty, $taskRequested, self::SCALE) >= 0;

                $task->forceFill([
                    'picked_qty' => $appliedQty,
                    'status' => $isFull
                        ? WarehousePickTask::STATUS_PICKED
                        : WarehousePickTask::STATUS_SHORT_PICKED,
                    'picked_by_user_id' => (int) $user->id,
                    'picked_at' => $scannedAt,
                ])->save();

                $this->advanceWaveProgress($lockedWave);
                $task = $task->refresh();
            }
        } elseif ($operationType === WmsOfflineScanOperation::OPERATION_PUTAWAY) {
            $movements[] = $this->postInboundMovement(
                $operation,
                $product,
                $warehouse,
                $effectiveBin,
                $effectiveLot,
                $appliedQty,
                $this->serverUnitCost($product, $effectiveLot),
                $scannedAt,
                $user,
                self::MOVEMENT_OFFLINE_PUTAWAY,
            );
        } elseif ($operationType === WmsOfflineScanOperation::OPERATION_BIN_TRANSFER && $destinationBin !== null) {
            $movements[] = $this->postOutboundMovement(
                $operation,
                $product,
                $warehouse,
                $effectiveBin,
                $effectiveLot,
                $appliedQty,
                $scannedAt,
                $user,
                self::MOVEMENT_OFFLINE_BIN_TRANSFER_OUT,
            );
            $movements[] = $this->postInboundMovement(
                $operation,
                $product,
                $warehouse,
                $destinationBin,
                $destinationLot,
                $appliedQty,
                $this->serverUnitCost($product, $effectiveLot),
                $scannedAt,
                $user,
                self::MOVEMENT_OFFLINE_BIN_TRANSFER_IN,
            );
        } else {
            $movements[] = $this->postOutboundMovement(
                $operation,
                $product,
                $warehouse,
                $effectiveBin,
                $effectiveLot,
                $appliedQty,
                $scannedAt,
                $user,
                self::MOVEMENT_OFFLINE_CYCLE_COUNT,
            );
        }

        $operation->refresh();
        $payload = $this->operationPayload(
            $operation,
            $movements,
            $task,
            $reservation,
            $requestedQty,
            $appliedQty,
            $resolutionStrategy,
            $supersedesClientId,
            $destinationBin,
            $destinationLot,
        );

        $operation->forceFill(['response_payload' => $payload])->save();

        return [
            'status' => 'applied',
            'http_status' => 201,
            'idempotent_replay' => false,
            'payload' => $payload,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{
     *     id: int,
     *     warehouse_bin_id: int,
     *     product_lot_id: int|null,
     *     remaining: string
     * }>  $reservationRows
     * @return array{
     *     status: string,
     *     http_status: int,
     *     idempotent_replay: bool,
     *     message: string,
     *     error_code: string,
     *     details: array<string, mixed>
     * }
     */
    private function conflictResult(
        array $data,
        User $user,
        int $companyId,
        string $clientOperationId,
        string $operationType,
        Warehouse $warehouse,
        WarehouseBin $bin,
        ?ProductLot $lot,
        Product $product,
        ?WarehousePickTask $task,
        ?WmsPickReservation $reservation,
        string $requestedQty,
        string $availableQty,
        array $reservationRows,
        ?string $resolutionStrategy,
        ?string $supersedesClientId,
        ?string $scannedBarcode,
        Carbon $scannedAt,
    ): array {
        $shortfall = $this->calculator->floorZero(bcsub($requestedQty, $availableQty, self::SCALE));
        $alternates = $this->calculator->alternateBinsLots(
            $companyId,
            (int) $warehouse->id,
            (int) $product->id,
            (int) $bin->id,
            $lot?->id,
            $reservationRows,
            $product->requiresTracking(),
        );

        $details = [
            'requested_qty' => $requestedQty,
            'available_qty' => $availableQty,
            'shortfall_qty' => $shortfall,
            'warehouse_bin_id' => (int) $bin->id,
            'product_id' => (int) $product->id,
            'product_lot_id' => $lot?->id,
            'alternate_bins_lots' => $alternates,
        ];

        $message = __('wms_offline.offline_stock_conflict', [
            'requested' => $requestedQty,
            'available' => $availableQty,
        ]);

        $conflictPayload = [
            'error_code' => WmsOfflineStockConflictException::ERROR_CODE,
            'message' => $message,
            'details' => $details,
            'conflict' => $details,
        ];

        WmsOfflineScanOperation::query()->create([
            'company_id' => $companyId,
            'branch_id' => (int) $warehouse->branch_id,
            'warehouse_id' => (int) $warehouse->id,
            'client_operation_id' => $clientOperationId,
            'operation_type' => $operationType,
            'target_ulid' => $this->canonicalTargetUlid($data, $task),
            'pick_task_id' => $task?->id,
            'reservation_id' => $reservation?->id,
            'warehouse_bin_id' => (int) $bin->id,
            'product_id' => (int) $product->id,
            'product_lot_id' => $lot?->id,
            'quantity' => $requestedQty,
            'applied_quantity' => self::ZERO,
            'scanned_barcode' => $scannedBarcode,
            'scanned_at' => $scannedAt,
            'status' => WmsOfflineScanOperation::STATUS_CONFLICT,
            'resolution_strategy' => $resolutionStrategy,
            'supersedes_operation_id' => $supersedesClientId,
            'performed_by' => (int) $user->id,
            'response_payload' => $conflictPayload,
        ]);

        return [
            'status' => 'conflict',
            'http_status' => 409,
            'idempotent_replay' => false,
            'message' => $message,
            'error_code' => WmsOfflineStockConflictException::ERROR_CODE,
            'details' => $details,
        ];
    }

    /**
     * @return array{
     *     status: string,
     *     http_status: int,
     *     idempotent_replay: bool,
     *     payload?: array<string, mixed>,
     *     message?: string,
     *     error_code?: string,
     *     details?: array<string, mixed>
     * }
     */
    private function replayResult(
        WmsOfflineScanOperation $operation,
        int $companyId,
        ?int $allowedBranchId,
    ): array {
        $this->assertOperationWarehouseAccessible($operation, $companyId, $allowedBranchId);
        $payload = $operation->response_payload ?? [];

        if ($operation->isConflict()) {
            $details = $payload['details'] ?? $payload['conflict'] ?? [];

            return [
                'status' => 'conflict',
                'http_status' => 409,
                'idempotent_replay' => true,
                'message' => (string) ($payload['message'] ?? __('wms_offline.offline_stock_conflict', [
                    'requested' => $this->formatDecimal4($operation->quantity),
                    'available' => self::ZERO,
                ])),
                'error_code' => WmsOfflineStockConflictException::ERROR_CODE,
                'details' => is_array($details) ? $details : [],
            ];
        }

        if (! isset($payload['client_operation_id'])) {
            $payload = [
                'id' => $operation->id,
                'ulid' => $operation->ulid,
                'client_operation_id' => $operation->client_operation_id,
                'operation_type' => $operation->operation_type,
                'status' => $operation->status,
                'warehouse_id' => $operation->warehouse_id,
                'branch_id' => $operation->branch_id,
                'warehouse_bin_id' => $operation->warehouse_bin_id,
                'product_id' => $operation->product_id,
                'product_lot_id' => $operation->product_lot_id,
                'quantity' => $this->formatDecimal4($operation->quantity),
                'requested_qty' => $this->formatDecimal4($operation->quantity),
                'applied_qty' => $this->formatDecimal4($operation->applied_quantity),
                'scanned_barcode' => $operation->scanned_barcode,
                'scanned_at' => $operation->scanned_at?->toIso8601String(),
                'resolution_strategy' => $operation->resolution_strategy,
                'supersedes_operation_id' => $operation->supersedes_operation_id,
            ];
        }

        $payload['idempotent_replay'] = true;

        return [
            'status' => 'applied',
            'http_status' => 200,
            'idempotent_replay' => true,
            'payload' => $payload,
        ];
    }

    private function findExistingOperation(int $companyId, string $clientOperationId): ?WmsOfflineScanOperation
    {
        return WmsOfflineScanOperation::query()
            ->where('company_id', $companyId)
            ->where('client_operation_id', $clientOperationId)
            ->first();
    }

    private function findSupersededOperation(int $companyId, string $identifier): ?WmsOfflineScanOperation
    {
        $identifier = trim($identifier);
        $query = WmsOfflineScanOperation::query()->where('company_id', $companyId);

        $query->where(function ($inner) use ($identifier): void {
            $inner->where('client_operation_id', $identifier)
                ->orWhere('ulid', strtolower($identifier));

            if (ctype_digit($identifier) && (int) $identifier > 0) {
                $inner->orWhere('id', (int) $identifier);
            }
        });

        return $query->first();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function inheritSuperseded(array $data, WmsOfflineScanOperation $superseded): array
    {
        $keys = [
            'operation_type',
            'warehouse_id',
            'warehouse_bin_id',
            'product_id',
            'product_lot_id',
            'quantity',
            'pick_task_id',
            'reservation_id',
            'target_ulid',
            'scanned_barcode',
            'scanned_at',
        ];

        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                continue;
            }

            $value = $superseded->getAttribute($key);

            if ($value instanceof Carbon) {
                $value = $value->toIso8601String();
            }

            if ($value !== null) {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: int, 2: int, 3: int, 4: int|null, 5: string}
     */
    private function requiredFields(array $data): array
    {
        $operationType = (string) ($data['operation_type'] ?? '');

        if (! in_array($operationType, WmsOfflineScanOperation::OPERATION_TYPES, true)) {
            throw ValidationException::withMessages([
                'operation_type' => __('wms_offline.operation_type_invalid'),
            ]);
        }

        $warehouseId = $this->requiredPositiveInt($data['warehouse_id'] ?? null, 'warehouse_id');
        $warehouseBinId = $this->requiredPositiveInt($data['warehouse_bin_id'] ?? null, 'warehouse_bin_id');
        $productId = $this->requiredPositiveInt($data['product_id'] ?? null, 'product_id');
        $productLotId = $this->optionalPositiveInt($data['product_lot_id'] ?? null, 'product_lot_id');
        $quantity = $this->parseQuantity($data['quantity'] ?? null);

        return [$operationType, $warehouseId, $warehouseBinId, $productId, $productLotId, $quantity];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolutionStrategy(array $data): ?string
    {
        if (! $this->hasValue($data['resolution_strategy'] ?? null)) {
            return null;
        }

        $strategy = trim((string) $data['resolution_strategy']);

        if (! in_array($strategy, WmsOfflineScanOperation::RESOLUTION_STRATEGIES, true)) {
            throw ValidationException::withMessages([
                'resolution_strategy' => __('wms_offline.resolution_strategy_invalid'),
            ]);
        }

        return $strategy;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function scannedAt(array $data): Carbon
    {
        if (! $this->hasValue($data['scanned_at'] ?? null)) {
            return Carbon::now();
        }

        return Carbon::parse((string) $data['scanned_at']);
    }

    private function resolveWarehouse(int $warehouseId, int $companyId, ?int $allowedBranchId): Warehouse
    {
        /** @var Warehouse|null $warehouse */
        $warehouse = Warehouse::query()
            ->whereKey($warehouseId)
            ->first(['id', 'branch_id', 'company_id']);

        if ($warehouse === null) {
            throw $this->scopeMismatch('warehouse_id');
        }

        $warehouseCompanyId = $warehouse->company_id !== null
            ? (int) $warehouse->company_id
            : ($warehouse->branch_id !== null
                ? (int) Branch::query()->whereKey($warehouse->branch_id)->value('company_id')
                : app(CompanyScopeResolver::class)->defaultCompanyId());

        if ($warehouseCompanyId !== $companyId) {
            throw $this->scopeMismatch('warehouse_id');
        }

        if ($warehouse->branch_id === null) {
            throw ApiErrorException::translated(
                422,
                'wms.warehouse_branch_missing',
                'wms.warehouse_branch_missing',
            );
        }

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }

        return $warehouse;
    }

    private function resolveProduct(int $productId, int $companyId, ?int $allowedBranchId): Product
    {
        /** @var Product|null $product */
        $product = Product::query()
            ->visibleToCompany($companyId)
            ->whereKey($productId)
            ->first();

        if ($product === null) {
            throw $this->scopeMismatch('product_id');
        }

        return $product;
    }

    private function resolveBin(int $binId, Warehouse $warehouse, int $companyId, bool $putaway): WarehouseBin
    {
        /** @var WarehouseBin|null $bin */
        $bin = WarehouseBin::query()
            ->whereKey($binId)
            ->first([
                'id',
                'company_id',
                'warehouse_id',
                'code',
                'barcode',
                'is_active',
                'is_pickable',
                'is_putaway_allowed',
            ]);

        if ($bin === null
            || (int) $bin->warehouse_id !== (int) $warehouse->id
            || (int) $bin->company_id !== $companyId) {
            throw ApiErrorException::translated(
                422,
                'wms.bin_scope_mismatch',
                'wms_api.bin_scope_mismatch',
            );
        }

        if (! $bin->is_active || ($putaway ? ! $bin->is_putaway_allowed : ! $bin->is_pickable)) {
            throw ApiErrorException::translated(
                422,
                $putaway ? 'wms.bin_putaway_forbidden' : 'wms.bin_pick_forbidden',
                $putaway ? 'wms_api.bin_putaway_forbidden' : 'wms_api.bin_pick_forbidden',
            );
        }

        return $bin;
    }

    private function resolveLot(
        Product $product,
        Warehouse $warehouse,
        int $companyId,
        ?int $lotId,
    ): ?ProductLot {
        if ($lotId === null) {
            if ($product->requiresTracking()) {
                throw $this->lotAllocationRequired();
            }

            return null;
        }

        if (! $product->requiresTracking()) {
            throw $this->scopeMismatch('product_lot_id');
        }

        return $this->resolveLotById($product, $warehouse, $companyId, $lotId);
    }

    private function resolveLotById(
        Product $product,
        Warehouse $warehouse,
        int $companyId,
        int $lotId,
    ): ProductLot {
        $query = ProductLot::query()
            ->whereKey($lotId)
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id);

        CompanyQueryScope::apply($query, $companyId);

        /** @var ProductLot|null $lot */
        $lot = $query->first();

        if ($lot === null) {
            throw $this->scopeMismatch('product_lot_id');
        }

        return $lot;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: WarehousePickTask|null, 1: WmsPickReservation|null}
     */
    private function resolveTarget(
        array $data,
        int $companyId,
        Warehouse $warehouse,
        Product $product,
        WarehouseBin $requestedBin,
        ?ProductLot $requestedLot,
    ): array {
        $task = null;
        $reservation = null;

        if ($this->hasValue($data['pick_task_id'] ?? null)) {
            $task = $this->resolvePickTaskReference($data['pick_task_id'], $companyId);
        }

        if ($this->hasValue($data['pick_task_ulid'] ?? null)) {
            $found = WarehousePickTask::query()
                ->where('company_id', $companyId)
                ->where('ulid', strtolower(trim((string) $data['pick_task_ulid'])))
                ->first();

            if ($found === null) {
                throw $this->scopeMismatch('pick_task_ulid');
            }

            if ($task !== null && (int) $task->id !== (int) $found->id) {
                throw $this->scopeMismatch('pick_task_id');
            }

            $task = $found;
        }

        if ($this->hasValue($data['reservation_id'] ?? null)) {
            $reservation = $this->resolveReservationReference($data['reservation_id'], $companyId);
        }

        if ($this->hasValue($data['reservation_ulid'] ?? null)) {
            $found = WmsPickReservation::query()
                ->where('company_id', $companyId)
                ->where('ulid', strtolower(trim((string) $data['reservation_ulid'])))
                ->first();

            if ($found === null) {
                throw $this->scopeMismatch('reservation_ulid');
            }

            if ($reservation !== null && (int) $reservation->id !== (int) $found->id) {
                throw $this->scopeMismatch('reservation_id');
            }

            $reservation = $found;
        }

        if ($task === null && $reservation === null && $this->hasValue($data['target_ulid'] ?? null)) {
            $target = strtolower(trim((string) $data['target_ulid']));
            $task = WarehousePickTask::query()
                ->where('company_id', $companyId)
                ->where('ulid', $target)
                ->first();

            if ($task === null) {
                $reservation = WmsPickReservation::query()
                    ->where('company_id', $companyId)
                    ->where('ulid', $target)
                    ->first();
            }

            if ($task === null && $reservation === null) {
                $wave = WarehousePickWave::query()
                    ->where('company_id', $companyId)
                    ->where('ulid', $target)
                    ->first();

                if ($wave !== null) {
                    $task = WarehousePickTask::query()
                        ->where('company_id', $companyId)
                        ->where('warehouse_pick_wave_id', $wave->id)
                        ->where('product_id', $product->id)
                        ->where('source_bin_id', $requestedBin->id)
                        ->where('status', WarehousePickTask::STATUS_PENDING)
                        ->when(
                            $requestedLot !== null,
                            fn ($query) => $query->where('product_lot_id', $requestedLot->id),
                            fn ($query) => $query->whereNull('product_lot_id'),
                        )
                        ->orderBy('id')
                        ->first();

                    if ($task === null) {
                        $task = WarehousePickTask::query()
                            ->where('company_id', $companyId)
                            ->where('warehouse_pick_wave_id', $wave->id)
                            ->where('product_id', $product->id)
                            ->where('status', WarehousePickTask::STATUS_PENDING)
                            ->orderBy('id')
                            ->first();
                    }
                }
            }

            if ($task === null && $reservation === null) {
                throw $this->scopeMismatch('target_ulid');
            }
        }

        if ($task !== null) {
            $wave = WarehousePickWave::query()
                ->whereKey($task->warehouse_pick_wave_id)
                ->where('company_id', $companyId)
                ->first(['id', 'warehouse_id']);

            if ($wave === null
                || (int) $wave->warehouse_id !== (int) $warehouse->id
                || (int) $task->product_id !== (int) $product->id) {
                throw $this->scopeMismatch('pick_task_id');
            }
        }

        if ($reservation !== null) {
            if ((int) $reservation->warehouse_id !== (int) $warehouse->id
                || (int) $reservation->product_id !== (int) $product->id) {
                throw $this->scopeMismatch('reservation_id');
            }

            if ($task === null) {
                $task = WarehousePickTask::query()
                    ->whereKey($reservation->warehouse_pick_task_id)
                    ->where('company_id', $companyId)
                    ->first();

                if ($task === null) {
                    throw $this->scopeMismatch('reservation_id');
                }

                $wave = WarehousePickWave::query()
                    ->whereKey($task->warehouse_pick_wave_id)
                    ->where('company_id', $companyId)
                    ->first(['id', 'warehouse_id']);

                if ($wave === null
                    || (int) $wave->warehouse_id !== (int) $warehouse->id
                    || (int) $task->product_id !== (int) $product->id) {
                    throw $this->scopeMismatch('reservation_id');
                }
            }

            if ((int) $reservation->warehouse_pick_task_id !== (int) $task->id) {
                throw $this->scopeMismatch('reservation_id');
            }
        }

        if ($task !== null && $reservation === null) {
            $reservation = WmsPickReservation::query()
                ->where('warehouse_pick_task_id', $task->id)
                ->where('company_id', $companyId)
                ->first();
        }

        return [$task, $reservation];
    }

    private function resolvePickTaskReference(mixed $value, int $companyId): WarehousePickTask
    {
        $query = WarehousePickTask::query()->where('company_id', $companyId);

        if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
            $query->whereKey((int) $value);
        } elseif (is_string($value) && Str::isUlid(trim($value))) {
            $query->where('ulid', strtolower(trim($value)));
        } else {
            throw ValidationException::withMessages([
                'pick_task_id' => __('wms_offline.pick_task_id_invalid'),
            ]);
        }

        $task = $query->first();

        if ($task === null) {
            throw $this->scopeMismatch('pick_task_id');
        }

        return $task;
    }

    private function resolveReservationReference(mixed $value, int $companyId): WmsPickReservation
    {
        $query = WmsPickReservation::query()->where('company_id', $companyId);

        if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
            $query->whereKey((int) $value);
        } elseif (is_string($value) && Str::isUlid(trim($value))) {
            $query->where('ulid', strtolower(trim($value)));
        } else {
            throw ValidationException::withMessages([
                'reservation_id' => __('wms_offline.reservation_id_invalid'),
            ]);
        }

        $reservation = $query->first();

        if ($reservation === null) {
            throw $this->scopeMismatch('reservation_id');
        }

        return $reservation;
    }

    private function assertPickTaskReady(
        WarehousePickTask $task,
        ?WarehousePickWave $wave,
        string $requestedQty,
    ): void {
        if ($wave === null || ! in_array($wave->status, [
            WarehousePickWave::STATUS_RELEASED,
            WarehousePickWave::STATUS_IN_PROGRESS,
        ], true)) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_wave_not_released',
                'wms_api.pick_wave_not_released',
            );
        }

        if (! $task->isOpen()) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_task_not_pending',
                'wms_api.pick_task_not_pending',
            );
        }

        if (bccomp($requestedQty, $this->decimal($task->requested_qty), self::SCALE) > 0) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_qty_exceeds_requested',
                'wms_api.pick_qty_exceeds_requested',
            );
        }
    }

    private function postOutboundMovement(
        WmsOfflineScanOperation $operation,
        Product $product,
        Warehouse $warehouse,
        WarehouseBin $bin,
        ?ProductLot $lot,
        string $quantity,
        Carbon $scannedAt,
        User $user,
        string $movementType,
    ): StockMovement {
        $movementQty = BcMath::round($quantity, 2);

        if (bccomp($movementQty, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'quantity' => __('wms_offline.quantity_must_be_positive'),
            ]);
        }

        $movement = $this->stockPosting->postWmsOfflineMovement([
            'movement_type' => $movementType,
            'reference_type' => WmsOfflineScanOperation::class,
            'reference_id' => $operation->id,
            'reference_number' => $operation->client_operation_id,
            'source_line_id' => $operation->id,
            'warehouse_id' => $warehouse->id,
            'warehouse_bin_id' => $bin->id,
            'product_id' => $product->id,
            'quantity_in' => 0,
            'quantity_out' => $movementQty,
            'unit_cost' => 0,
            'notes' => 'WMS offline ' . $operation->operation_type,
            'moved_at' => $scannedAt,
            'created_by' => $user->id,
        ], $product);

        if ($lot !== null) {
            $onHand = $this->decimal($lot->qty_on_hand);
            $newOnHand = BcMath::round($this->calculator->floorZero(bcsub($onHand, $movementQty, self::SCALE)), 2);

            $lot->forceFill([
                'qty_on_hand' => $newOnHand,
                'status' => bccomp($newOnHand, '0.00', 2) <= 0
                    ? ProductLot::STATUS_DEPLETED
                    : $lot->status,
            ])->save();

            StockMovementLot::query()->create([
                'stock_movement_id' => $movement->id,
                'product_lot_id' => $lot->id,
                'product_serial_id' => null,
                'quantity' => $movementQty,
                'unit_cost' => BcMath::round($this->decimal($lot->unit_cost), 2),
            ]);
        }

        $this->stockPosting->rebuildBalances([[(int) $product->id, (int) $warehouse->id]]);

        return $movement->refresh();
    }

    private function postInboundMovement(
        WmsOfflineScanOperation $operation,
        Product $product,
        Warehouse $warehouse,
        WarehouseBin $bin,
        ?ProductLot $lot,
        string $quantity,
        string $unitCost,
        Carbon $scannedAt,
        User $user,
        string $movementType,
    ): StockMovement {
        $movementQty = BcMath::round($quantity, 2);

        if (bccomp($movementQty, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'quantity' => __('wms_offline.quantity_must_be_positive'),
            ]);
        }

        $movement = $this->stockPosting->postWmsOfflineMovement([
            'movement_type' => $movementType,
            'reference_type' => WmsOfflineScanOperation::class,
            'reference_id' => $operation->id,
            'reference_number' => $operation->client_operation_id,
            'source_line_id' => $operation->id,
            'warehouse_id' => $warehouse->id,
            'warehouse_bin_id' => $bin->id,
            'product_id' => $product->id,
            'quantity_in' => $movementQty,
            'quantity_out' => 0,
            'unit_cost' => BcMath::round($unitCost, 2),
            'notes' => 'WMS offline ' . $operation->operation_type,
            'moved_at' => $scannedAt,
            'created_by' => $user->id,
        ], $product);

        if ($lot !== null) {
            $onHand = $this->decimal($lot->qty_on_hand);
            $newOnHand = BcMath::round(bcadd($onHand, $movementQty, self::SCALE), 2);

            $lot->forceFill([
                'qty_on_hand' => $newOnHand,
                'status' => $lot->status === ProductLot::STATUS_DEPLETED
                    ? ProductLot::STATUS_ACTIVE
                    : $lot->status,
            ])->save();

            StockMovementLot::query()->create([
                'stock_movement_id' => $movement->id,
                'product_lot_id' => $lot->id,
                'product_serial_id' => null,
                'quantity' => $movementQty,
                'unit_cost' => BcMath::round($unitCost, 2),
            ]);
        }

        $this->stockPosting->rebuildBalances([[(int) $product->id, (int) $warehouse->id]]);

        return $movement->refresh();
    }

    private function serverUnitCost(Product $product, ?ProductLot $lot): string
    {
        if ($lot !== null) {
            return $this->decimal($lot->unit_cost);
        }

        return $this->decimal($product->cost ?? 0);
    }

    /**
     * @param  list<StockMovement>  $movements
     * @return array<string, mixed>
     */
    private function operationPayload(
        WmsOfflineScanOperation $operation,
        array $movements,
        ?WarehousePickTask $task,
        ?WmsPickReservation $reservation,
        string $requestedQty,
        string $appliedQty,
        ?string $resolutionStrategy,
        ?string $supersedesClientId,
        ?WarehouseBin $destinationBin,
        ?ProductLot $destinationLot,
    ): array {
        $movementPayloads = array_map(
            fn (StockMovement $movement): array => $this->movementPayload($movement),
            $movements,
        );
        $primary = $movementPayloads[0] ?? null;

        return [
            'id' => $operation->id,
            'ulid' => $operation->ulid,
            'client_operation_id' => $operation->client_operation_id,
            'operation_type' => $operation->operation_type,
            'status' => WmsOfflineScanOperation::STATUS_APPLIED,
            'warehouse_id' => $operation->warehouse_id,
            'branch_id' => $operation->branch_id,
            'warehouse_bin_id' => $operation->warehouse_bin_id,
            'product_id' => $operation->product_id,
            'product_lot_id' => $operation->product_lot_id,
            'quantity' => $this->formatDecimal4($operation->quantity),
            'requested_qty' => $this->formatDecimal4($requestedQty),
            'applied_qty' => $this->formatDecimal4($appliedQty),
            'shortfall_qty' => $this->formatDecimal4(
                $this->calculator->floorZero(bcsub($requestedQty, $appliedQty, self::SCALE)),
            ),
            'scanned_barcode' => $operation->scanned_barcode,
            'scanned_at' => $operation->scanned_at?->toIso8601String(),
            'pick_task_id' => $operation->pick_task_id,
            'reservation_id' => $operation->reservation_id,
            'target_ulid' => $operation->target_ulid,
            'resolution_strategy' => $resolutionStrategy,
            'supersedes_operation_id' => $supersedesClientId,
            'destination_warehouse_bin_id' => $destinationBin?->id,
            'destination_product_lot_id' => $destinationLot?->id,
            'stock_movement_id' => $primary['id'] ?? null,
            'stock_movement' => $primary,
            'stock_movements' => $movementPayloads,
            'unit_cost' => $primary['unit_cost'] ?? null,
            'reservation_status' => $reservation?->status,
            'reservation_fulfilled_qty' => $reservation === null
                ? null
                : $this->formatDecimal4($reservation->fulfilled_qty),
            'task_status' => $task?->status,
            'task_picked_qty' => $task === null ? null : $this->formatDecimal4($task->picked_qty),
            'idempotent_replay' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function movementPayload(StockMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'movement_type' => $movement->movement_type,
            'warehouse_id' => $movement->warehouse_id,
            'warehouse_bin_id' => $movement->warehouse_bin_id,
            'product_id' => $movement->product_id,
            'quantity_in' => (string) $movement->quantity_in,
            'quantity_out' => (string) $movement->quantity_out,
            'unit_cost' => $movement->unit_cost === null ? null : (string) $movement->unit_cost,
            'average_cost_after' => $movement->average_cost_after === null
                ? null
                : (string) $movement->average_cost_after,
            'balance_after' => (string) $movement->balance_after,
            'moved_at' => $movement->moved_at->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function canonicalTargetUlid(array $data, ?WarehousePickTask $task): ?string
    {
        if ($this->hasValue($data['target_ulid'] ?? null)) {
            return trim((string) $data['target_ulid']);
        }

        // Reservasi selalu ikut tugasnya (resolveTarget menurunkan tugas dari reservasi), jadi tugas cukup.
        return $task?->ulid;
    }

    private function assertOperationWarehouseAccessible(
        WmsOfflineScanOperation $operation,
        int $companyId,
        ?int $allowedBranchId,
    ): void {
        if ((int) $operation->company_id !== $companyId) {
            throw new NotFoundHttpException;
        }

        /** @var Warehouse|null $warehouse */
        $warehouse = Warehouse::query()
            ->whereKey($operation->warehouse_id)
            ->first(['id', 'branch_id', 'company_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function requiredPositiveInt(mixed $value, string $field): int
    {
        $parsed = $this->optionalPositiveInt($value, $field);

        if ($parsed === null) {
            throw ValidationException::withMessages([
                $field => __('wms_offline.field_required', ['field' => $field]),
            ]);
        }

        return $parsed;
    }

    private function optionalPositiveInt(mixed $value, string $field): ?int
    {
        if (! $this->hasValue($value)) {
            return null;
        }

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9]\d*\z/', trim($value)) === 1) {
            return (int) trim($value);
        }

        throw ValidationException::withMessages([
            $field => __('wms_offline.field_integer', ['field' => $field]),
        ]);
    }

    private function parseQuantity(mixed $value): string
    {
        if (! is_scalar($value)) {
            throw ValidationException::withMessages([
                'quantity' => __('wms_offline.quantity_required'),
            ]);
        }

        $text = trim((string) $value);

        if ($text === '' || preg_match('/^\d{1,14}(\.\d{1,4})?$/', $text) !== 1) {
            throw ValidationException::withMessages([
                'quantity' => __('wms_offline.quantity_numeric'),
            ]);
        }

        $quantity = bcadd($text, '0', self::SCALE);

        if (bccomp($quantity, self::ZERO, self::SCALE) <= 0) {
            throw ValidationException::withMessages([
                'quantity' => __('wms_offline.quantity_must_be_positive'),
            ]);
        }

        return $quantity;
    }

    private function decimal(mixed $raw): string
    {
        if (is_int($raw) || is_float($raw)) {
            return bcadd((string) $raw, '0', self::SCALE);
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ($trimmed !== '' && is_numeric($trimmed) && ! str_contains(strtolower($trimmed), 'e')) {
                return bcadd($trimmed, '0', self::SCALE);
            }
        }

        return self::ZERO;
    }

    private function formatDecimal4(mixed $raw): string
    {
        return $this->calculator->floorZero($this->decimal($raw));
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function hasValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        return true;
    }

    private function lotAllocationRequired(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'wms.lot_allocation_required',
            'wms_api.lot_allocation_required',
        );
    }

    private function scopeMismatch(string $field): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'wms.offline_scan_scope_mismatch',
            'wms_offline.scope_mismatch',
            ['field' => $field],
        );
    }

    private function assertOperationPermission(User $user, string $operationType): void
    {
        $permissions = match ($operationType) {
            WmsOfflineScanOperation::OPERATION_PICK => [
                'warehouse_pick_wave.confirm_pick',
            ],
            WmsOfflineScanOperation::OPERATION_PUTAWAY => [
                'goods_receipt.create',
                'goods_receipt.edit',
                'warehouse_putaway_rule.create',
                'warehouse_putaway_rule.edit',
                'warehouse_putaway_rule.manage',
                'stock_adjustment.create',
                'stock_adjustment.edit',
            ],
            WmsOfflineScanOperation::OPERATION_CYCLE_COUNT => [
                'stock_adjustment.create',
                'stock_adjustment.edit',
            ],
            WmsOfflineScanOperation::OPERATION_BIN_TRANSFER => [
                'stock_transfer.create',
                'stock_transfer.edit',
                'stock_adjustment.create',
                'stock_adjustment.edit',
            ],
            default => [],
        };

        if ($permissions === []) {
            return;
        }

        $employee = $user->employee;

        if ($employee === null || ! $employee->permissions()->whereIn('name', $permissions)->exists()) {
            throw ApiErrorException::translated(
                403,
                'permission.denied',
                'You do not have permission to perform this action.',
            );
        }
    }
}
