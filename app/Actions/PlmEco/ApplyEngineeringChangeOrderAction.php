<?php

namespace App\Actions\PlmEco;

use App\Exceptions\ApiErrorException;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\EngineeringChangeOrder;
use App\Models\EngineeringChangeOrderImpact;
use App\Models\ProductionOrder;
use App\Services\Manufacturing\BomCycleDetector;
use App\Support\DomainEvents\ErpDomainEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Transisi versi BOM atomik dari Engineering Change Order yang sudah disetujui (T9B-PR5, #1677).
 *
 * Aturan Oracle Amendment #7:
 * - Kunci ECO + BomHeader, wajib status `approved`.
 * - Tolak aktivasi dini bila `effective_date` di masa depan (single-active-version guard).
 * - Validasi komponen target tidak kosong dan bebas siklus sebelum mengarsipkan versi aktif.
 * - Arsipkan versi aktif sebelumnya (`effective_to = effective_date - 1 hari`) lalu aktifkan target.
 * - Catat dampak perintah produksi berjalan tanpa mengubah status atau snapshot item-nya.
 * - Pancarkan `ErpDomainEvent` hanya setelah transaksi commit.
 */
class ApplyEngineeringChangeOrderAction
{
    public function __construct(private readonly BomCycleDetector $cycles) {}

    public function execute(EngineeringChangeOrder $eco): EngineeringChangeOrder
    {
        return DB::transaction(function () use ($eco): EngineeringChangeOrder {
            /** @var EngineeringChangeOrder $lockedEco */
            $lockedEco = EngineeringChangeOrder::query()->whereKey($eco->id)->lockForUpdate()->firstOrFail();

            /** @var BomHeader $header */
            $header = BomHeader::query()->whereKey($lockedEco->bom_header_id)->lockForUpdate()->firstOrFail();

            if ($lockedEco->status !== EngineeringChangeOrder::STATUS_APPROVED) {
                throw ApiErrorException::translated(422, 'plm_eco.not_approved', 'plm_eco.not_approved');
            }

            $effectiveDate = $lockedEco->effective_date;

            if ($effectiveDate->gt(Carbon::today())) {
                throw ApiErrorException::translated(422, 'plm_eco.effective_date_in_future', 'plm_eco.effective_date_in_future');
            }

            /** @var BomVersion $targetVersion */
            $targetVersion = BomVersion::query()
                ->where('bom_header_id', $header->id)
                ->whereKey($lockedEco->target_bom_version_id)
                ->lockForUpdate()
                ->firstOrFail();

            $componentIds = BillOfMaterial::query()
                ->where('bom_version_id', $targetVersion->id)
                ->pluck('raw_material_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if ($componentIds === []) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_version_empty', 'manufacturing.bom_version_empty');
            }

            try {
                $this->cycles->assertValid((int) $header->finished_product_id, $componentIds, $header->id);
            } catch (ApiErrorException $exception) {
                if ($exception->errorCode === 'manufacturing.bom_cycle_detected') {
                    throw ApiErrorException::translated(422, 'plm_eco.bom_cycle_detected', 'plm_eco.bom_cycle_detected');
                }

                throw $exception;
            }

            $userId = Auth::id() !== null ? (int) Auth::id() : null;
            $effectiveDateString = $effectiveDate->toDateString();
            $previousEffectiveEnd = $effectiveDate->copy()->subDay()->toDateString();

            $activeVersions = BomVersion::query()
                ->where('bom_header_id', $header->id)
                ->where('status', BomVersion::STATUS_ACTIVE)
                ->where('id', '!=', $targetVersion->id)
                ->lockForUpdate()
                ->get();

            foreach ($activeVersions as $activeVersion) {
                $activeVersion->update([
                    'status' => BomVersion::STATUS_ARCHIVED,
                    'effective_to' => $previousEffectiveEnd,
                    'updated_by' => $userId,
                ]);
            }

            // Target version sudah memiliki baris BillOfMaterial sendiri; tidak ada output
            // tambahan yang perlu disalin pada Wave 1 (bom_version_outputs menyusul di Wave 2).
            $targetVersion->update([
                'status' => BomVersion::STATUS_ACTIVE,
                'effective_from' => $effectiveDateString,
                'effective_to' => null,
                'updated_by' => $userId,
            ]);

            $companyId = $header->company_id !== null ? (int) $header->company_id : (int) $lockedEco->company_id;

            $inFlightOrders = ProductionOrder::query()
                ->where('company_id', $companyId)
                ->where('product_id', $header->finished_product_id)
                ->whereIn('status', [
                    ProductionOrder::STATUS_DRAFT,
                    ProductionOrder::STATUS_RELEASED,
                    ProductionOrder::STATUS_IN_PROGRESS,
                ])
                ->get();

            foreach ($inFlightOrders as $productionOrder) {
                EngineeringChangeOrderImpact::query()->updateOrCreate(
                    [
                        'engineering_change_order_id' => $lockedEco->id,
                        'production_order_id' => $productionOrder->id,
                    ],
                    [
                        'company_id' => $companyId,
                        'disposition' => $lockedEco->in_flight_wo_policy,
                        'notes' => null,
                    ],
                );
            }

            $lockedEco->update([
                'status' => EngineeringChangeOrder::STATUS_APPLIED,
                'applied_by' => $userId,
                'applied_at' => now(),
            ]);

            DB::afterCommit(function () use ($lockedEco, $header, $targetVersion, $userId): void {
                Event::dispatch(new ErpDomainEvent(
                    eventName: 'plm_eco.applied',
                    companyId: (int) $lockedEco->company_id,
                    branchId: $lockedEco->branch_id !== null ? (int) $lockedEco->branch_id : null,
                    subjectType: EngineeringChangeOrder::class,
                    subjectId: $lockedEco->id,
                    subjectUlid: $lockedEco->ulid,
                    payload: [
                        'eco_number' => $lockedEco->eco_number,
                        'status' => $lockedEco->status,
                        'bom_header_id' => (int) $header->id,
                        'source_bom_version_id' => $lockedEco->source_bom_version_id !== null
                            ? (int) $lockedEco->source_bom_version_id
                            : null,
                        'target_bom_version_id' => (int) $targetVersion->id,
                        'effective_date' => $lockedEco->effective_date->toDateString(),
                        'in_flight_wo_policy' => $lockedEco->in_flight_wo_policy,
                        'applied_by' => $userId,
                        'applied_at' => $lockedEco->applied_at?->toIso8601String(),
                    ],
                    idempotencyKey: 'plm_eco.applied:' . $lockedEco->ulid,
                ));
            });

            return $lockedEco->refresh();
        });
    }
}
