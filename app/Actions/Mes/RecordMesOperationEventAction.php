<?php

namespace App\Actions\Mes;

use App\Actions\Manufacturing\CompleteProductionOrderAction;
use App\Exceptions\ApiErrorException;
use App\Models\MesOperationLog;
use App\Models\MesWorkSession;
use App\Models\ProductionOrder;
use App\Models\ProductLot;
use App\Models\User;
use App\Models\WorkCenter;
use App\Services\Wms\Gs1BarcodeParser;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mesin event idempoten Shop-Floor Tablet MES (T9B-PR7, #1684).
 *
 * Invarian Oracle Amendment #8:
 * 1. Di dalam transaksi, kunci `ProductionOrder` lalu periksa `(company_id, client_event_uuid)`:
 *    payload hash sama -> replay 200 tanpa hitung ganda; payload hash beda -> 409.
 * 2. Transisi state sesi: `start` (released/in_progress), `pause`, `resume`,
 *    `record_output`/`record_scrap` hanya menambah kuantitas WIP sesi (tanpa posting stok/GL),
 *    `scan_material` memvalidasi GS1-128 AI 10 dan mencocokkan `ProductLot` bahan baku order,
 *    `complete_order` menutup sesi lalu mendelegasikan SEKALI ke `CompleteProductionOrderAction`.
 */
class RecordMesOperationEventAction
{
    public function __construct(
        private readonly CompleteProductionOrderAction $completeProductionOrder,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{replayed: bool, log: MesOperationLog, session: MesWorkSession|null, production_order: ProductionOrder|null}
     */
    public function execute(array $payload, int $companyId, ?int $allowedBranchId = null, ?User $user = null): array
    {
        $clientEventUuid = trim((string) ($payload['client_event_uuid'] ?? ''));
        $eventType = (string) ($payload['event_type'] ?? '');
        $productionOrderId = (int) ($payload['production_order_id'] ?? 0);
        $workCenterId = (int) ($payload['work_center_id'] ?? 0);

        if ($clientEventUuid === '' || ! in_array($eventType, MesOperationLog::EVENT_TYPES, true)) {
            throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
        }

        $goodQty = $this->normalizeQuantity($payload['good_qty'] ?? null);
        $scrapQty = $this->normalizeQuantity($payload['scrap_qty'] ?? null);
        $scannedGs1Raw = $this->normalizeNullableString($payload['scanned_gs1_raw'] ?? null);
        $scrapReasonCode = $this->normalizeNullableString($payload['scrap_reason_code'] ?? null);
        $occurredAt = isset($payload['occurred_at'])
            ? Carbon::parse((string) $payload['occurred_at'])
            : now();
        $payloadHash = $this->payloadHash(
            $productionOrderId,
            $workCenterId,
            $eventType,
            $goodQty,
            $scrapQty,
            $scannedGs1Raw,
        );

        $actor = $user ?? (Auth::user() instanceof User ? Auth::user() : null);

        return DB::transaction(function () use (
            $companyId,
            $allowedBranchId,
            $actor,
            $clientEventUuid,
            $eventType,
            $productionOrderId,
            $workCenterId,
            $goodQty,
            $scrapQty,
            $scrapReasonCode,
            $scannedGs1Raw,
            $occurredAt,
            $payloadHash,
            $payload,
        ): array {
            $orderQuery = ProductionOrder::query()->whereKey($productionOrderId);
            CompanyQueryScope::apply($orderQuery, $companyId);

            if ($allowedBranchId !== null) {
                $orderQuery->where('branch_id', $allowedBranchId);
            }

            /** @var ProductionOrder|null $order */
            $order = $orderQuery->lockForUpdate()->first();

            if ($order === null) {
                throw new NotFoundHttpException;
            }

            $existingLog = MesOperationLog::query()
                ->where('company_id', $companyId)
                ->where('client_event_uuid', $clientEventUuid)
                ->lockForUpdate()
                ->first();

            if ($existingLog !== null) {
                if (! hash_equals($existingLog->payload_hash, $payloadHash)) {
                    throw ApiErrorException::translated(409, 'mes.idempotency_payload_conflict', 'mes.idempotency_payload_conflict');
                }

                return [
                    'replayed' => true,
                    'log' => $existingLog,
                    'session' => $existingLog->session,
                    'production_order' => $order,
                ];
            }

            $workCenter = WorkCenter::query()
                ->whereKey($workCenterId)
                ->where('company_id', $companyId)
                ->first();

            if ($workCenter === null) {
                throw new NotFoundHttpException;
            }

            if (
                $workCenter->branch_id !== null
                && $order->branch_id !== null
                && (int) $workCenter->branch_id !== (int) $order->branch_id
            ) {
                throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
            }

            $openSession = MesWorkSession::query()
                ->where('company_id', $companyId)
                ->where('production_order_id', $order->id)
                ->where('work_center_id', $workCenter->id)
                ->whereIn('status', [MesWorkSession::STATUS_ACTIVE, MesWorkSession::STATUS_PAUSED])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $session = $openSession;
            $resolvedLot = null;
            $logGoodQty = $goodQty;
            $logScrapQty = $scrapQty;

            switch ($eventType) {
                case MesOperationLog::EVENT_START:
                    if (! in_array($order->status, [ProductionOrder::STATUS_RELEASED, ProductionOrder::STATUS_IN_PROGRESS], true)) {
                        throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
                    }

                    if ($session !== null) {
                        if ($session->status === MesWorkSession::STATUS_ACTIVE) {
                            throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
                        }

                        $session->forceFill([
                            'status' => MesWorkSession::STATUS_ACTIVE,
                            'started_at' => now(),
                            'paused_at' => null,
                        ])->save();
                    } else {
                        $session = MesWorkSession::query()->create([
                            'company_id' => $companyId,
                            'branch_id' => $order->branch_id,
                            'production_order_id' => $order->id,
                            'bom_routing_operation_id' => $payload['bom_routing_operation_id'] ?? null,
                            'work_center_id' => $workCenter->id,
                            'operator_employee_id' => $payload['operator_employee_id'] ?? null,
                            'status' => MesWorkSession::STATUS_ACTIVE,
                            'started_at' => now(),
                            'accumulated_active_seconds' => 0,
                            'reported_good_qty' => '0.0000',
                            'reported_scrap_qty' => '0.0000',
                            'created_by' => $actor?->id,
                        ]);
                    }

                    break;

                case MesOperationLog::EVENT_PAUSE:
                    if ($session === null || $session->status !== MesWorkSession::STATUS_ACTIVE) {
                        throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
                    }

                    $elapsed = max(0, now()->getTimestamp() - $session->started_at->getTimestamp());
                    $session->forceFill([
                        'accumulated_active_seconds' => (int) $session->accumulated_active_seconds + $elapsed,
                        'status' => MesWorkSession::STATUS_PAUSED,
                        'paused_at' => now(),
                    ])->save();

                    break;

                case MesOperationLog::EVENT_RESUME:
                    if ($session === null || $session->status !== MesWorkSession::STATUS_PAUSED) {
                        throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
                    }

                    $session->forceFill([
                        'status' => MesWorkSession::STATUS_ACTIVE,
                        'started_at' => now(),
                        'paused_at' => null,
                    ])->save();

                    break;

                case MesOperationLog::EVENT_RECORD_OUTPUT:
                    if ($session === null || $session->status !== MesWorkSession::STATUS_ACTIVE || bccomp($goodQty, '0', 4) <= 0) {
                        throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
                    }

                    $session->forceFill([
                        'reported_good_qty' => bcadd((string) $session->reported_good_qty, $goodQty, 4),
                    ])->save();

                    break;

                case MesOperationLog::EVENT_RECORD_SCRAP:
                    if ($session === null || $session->status !== MesWorkSession::STATUS_ACTIVE || bccomp($scrapQty, '0', 4) <= 0) {
                        throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
                    }

                    $session->forceFill([
                        'reported_scrap_qty' => bcadd((string) $session->reported_scrap_qty, $scrapQty, 4),
                    ])->save();

                    break;

                case MesOperationLog::EVENT_SCAN_MATERIAL:
                    if ($scannedGs1Raw === null || $scannedGs1Raw === '') {
                        throw ApiErrorException::translated(422, 'mes.invalid_gs1_lot', 'mes.invalid_gs1_lot');
                    }

                    $parsed = Gs1BarcodeParser::parse($scannedGs1Raw);
                    $lotNumber = $parsed['valid'] ? $parsed['lot_number'] : null;

                    if (! is_string($lotNumber) || $lotNumber === '') {
                        throw ApiErrorException::translated(422, 'mes.invalid_gs1_lot', 'mes.invalid_gs1_lot');
                    }

                    $productIds = $order->items()
                        ->pluck('product_id')
                        ->map(fn ($productId): int => (int) $productId)
                        ->all();

                    if ($productIds === []) {
                        throw ApiErrorException::translated(422, 'mes.invalid_gs1_lot', 'mes.invalid_gs1_lot');
                    }

                    $lotQuery = ProductLot::query()
                        ->where('lot_number', $lotNumber)
                        ->whereIn('product_id', $productIds);
                    CompanyQueryScope::apply($lotQuery, $companyId);

                    if ($allowedBranchId !== null) {
                        $lotQuery->where('branch_id', $allowedBranchId);
                    }

                    $resolvedLot = $lotQuery->orderByDesc('id')->first();

                    if ($resolvedLot === null) {
                        throw ApiErrorException::translated(422, 'mes.invalid_gs1_lot', 'mes.invalid_gs1_lot');
                    }

                    break;

                case MesOperationLog::EVENT_COMPLETE_ORDER:
                    if ($order->status !== ProductionOrder::STATUS_IN_PROGRESS) {
                        throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
                    }

                    if ($actor === null || ! $actor->employee?->hasPermission('mes.complete')) {
                        throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
                    }

                    $now = now();
                    $openSessions = MesWorkSession::query()
                        ->where('company_id', $companyId)
                        ->where('production_order_id', $order->id)
                        ->whereIn('status', [MesWorkSession::STATUS_ACTIVE, MesWorkSession::STATUS_PAUSED])
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    $mesOverhead = '0.00';

                    foreach ($openSessions as $open) {
                        $elapsed = $open->status === MesWorkSession::STATUS_ACTIVE
                            ? max(0, $now->getTimestamp() - $open->started_at->getTimestamp())
                            : 0;
                        $accumulated = (int) $open->accumulated_active_seconds + $elapsed;

                        $open->forceFill([
                            'accumulated_active_seconds' => $accumulated,
                            'status' => MesWorkSession::STATUS_COMPLETED,
                            'ended_at' => $now,
                        ])->save();

                        if ($accumulated > 0) {
                            $center = WorkCenter::query()->find($open->work_center_id);

                            if ($center !== null) {
                                $hours = bcdiv((string) $accumulated, '3600', 8);
                                $rate = bcadd((string) $center->run_rate_per_hour, (string) $center->overhead_rate_per_hour, 4);
                                $mesOverhead = bcadd($mesOverhead, bcmul($hours, $rate, 8), 8);
                            }
                        }
                    }

                    $mesOverhead = BcMath::round($mesOverhead, 2);
                    $overheadCost = bccomp($mesOverhead, '0', 2) > 0 ? $mesOverhead : null;

                    $reportedGood = '0.0000';
                    $reportedScrap = '0.0000';

                    foreach (MesWorkSession::query()
                        ->where('company_id', $companyId)
                        ->where('production_order_id', $order->id)
                        ->get() as $orderSession) {
                        $reportedGood = bcadd($reportedGood, (string) $orderSession->reported_good_qty, 4);
                        $reportedScrap = bcadd($reportedScrap, (string) $orderSession->reported_scrap_qty, 4);
                    }

                    $quantityCompleted = bccomp($goodQty, '0', 4) > 0 ? $goodQty : $reportedGood;
                    $quantityScrapped = bccomp($scrapQty, '0', 4) > 0 ? $scrapQty : $reportedScrap;

                    $order = $this->completeProductionOrder->execute(
                        $order,
                        $occurredAt->toDateString(),
                        $quantityCompleted,
                        $quantityScrapped,
                        $overheadCost,
                    );

                    $session = $openSessions->last() ?? $session;
                    $logGoodQty = $quantityCompleted;
                    $logScrapQty = $quantityScrapped;

                    break;

                default:
                    throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
            }

            $log = MesOperationLog::query()->create([
                'company_id' => $companyId,
                'mes_work_session_id' => $session?->id,
                'production_order_id' => $order->id,
                'bom_routing_operation_id' => $payload['bom_routing_operation_id'] ?? $session?->bom_routing_operation_id,
                'work_center_id' => $workCenter->id,
                'operator_employee_id' => $payload['operator_employee_id'] ?? $session?->operator_employee_id,
                'client_event_uuid' => $clientEventUuid,
                'event_type' => $eventType,
                'payload_hash' => $payloadHash,
                'good_qty' => $logGoodQty,
                'scrap_qty' => $logScrapQty,
                'scrap_reason_code' => $scrapReasonCode,
                'scanned_gs1_raw' => $scannedGs1Raw,
                'resolved_product_lot_id' => $resolvedLot?->id,
                'occurred_at' => $occurredAt,
                'created_by' => $actor?->id,
            ]);

            return [
                'replayed' => false,
                'log' => $log,
                'session' => $session,
                'production_order' => $order,
            ];
        });
    }

    private function normalizeQuantity(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.0000';
        }

        $raw = is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';

        if (preg_match('/^\d+(?:\.\d+)?$/', $raw) !== 1) {
            throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
        }

        return bcadd($raw, '0', 4);
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function payloadHash(
        int $productionOrderId,
        int $workCenterId,
        string $eventType,
        string $goodQty,
        string $scrapQty,
        ?string $scannedGs1Raw,
    ): string {
        $canonical = json_encode([
            'production_order_id' => $productionOrderId,
            'work_center_id' => $workCenterId,
            'event_type' => $eventType,
            'good_qty' => $goodQty,
            'scrap_qty' => $scrapQty,
            'scanned_gs1_raw' => $scannedGs1Raw,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return hash('sha256', $canonical);
    }
}
