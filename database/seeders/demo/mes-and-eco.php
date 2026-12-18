<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRoutingOperation;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EngineeringChangeOrder;
use App\Models\EngineeringChangeOrderImpact;
use App\Models\MesOperationLog;
use App\Models\MesWorkSession;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkCenter;
use Database\Seeders\DemoMasterData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Drop-in demo seeder PLM Engineering Change Orders dan Shop-Floor MES.
 *
 * Idempoten: seluruh baris dikunci pada kunci alami (nomor ECO, nomor versi BOM,
 * ULID sesi tetap, dan UUID event klien) sehingga seed ulang tidak menggandakan
 * data. Hanya menambah versi BOM draf untuk usulan perubahan; versi aktif setiap
 * header BOM tidak pernah diubah sehingga invarian satu versi aktif tetap terjaga.
 */
return new class extends Seeder
{
    private const SESSION_ACTIVE_ULID = '01ma42mg0031jah6b74jb2danh';

    private const SESSION_PAUSED_ULID = '01ma462bm0rh5kseq4m6pdy6vj';

    private const SESSION_COMPLETED_ULID = '01ma49g780k8pcast4prfb1mr4';

    private const MATERIAL_LOT_NUMBER = 'LOT-BUSA-2612';

    private const GS1_SCAN_ACTIVE = '(01)08991234567891(17)270200(10)LOT-BUSA-2612(30)24';

    private const GS1_SCAN_PAUSED = '(01)08991234567891(17)270200(10)LOT-BUSA-2612(30)12';

    private const GS1_SCAN_COMPLETED = '(01)08991234567891(17)270200(10)LOT-BUSA-2612(30)10';

    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $branch = Branch::query()
            ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
            ->first()
            ?? Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $companyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : (int) Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        if ($companyId <= 0) {
            return;
        }

        $requester = User::query()->where('email', config('app.admin'))->first()
            ?? User::query()->orderBy('id')->first();

        $approver = $requester !== null
            ? (User::query()->where('id', '!=', $requester->id)->orderBy('id')->first() ?? $requester)
            : null;

        $this->seedEngineeringChangeOrders($companyId, $branch, $requester, $approver);
        $this->seedShopFloorMes($companyId, $branch, $requester);
    }

    private function seedEngineeringChangeOrders(
        int $companyId,
        Branch $branch,
        ?User $requester,
        ?User $approver,
    ): void {
        $frameHeader = $this->findBomHeader('BOM-2026-0001', $companyId);
        $chairHeader = $this->findBomHeader('BOM-2026-0002', $companyId);
        $deskHeader = $this->findBomHeader('BOM-FG-FURN-001', $companyId);

        if ($frameHeader !== null) {
            $this->seedAppliedFrameEco($frameHeader, $branch, $companyId, $requester, $approver);
        }

        if ($chairHeader !== null) {
            $this->seedChairEcos($chairHeader, $branch, $companyId, $requester, $approver);
        }

        if ($deskHeader !== null) {
            $this->seedSubmittedDeskEco($deskHeader, $branch, $companyId, $requester);
        }
    }

    private function seedAppliedFrameEco(
        BomHeader $header,
        Branch $branch,
        int $companyId,
        ?User $requester,
        ?User $approver,
    ): void {
        $source = $this->versionByNumber($header, 1);
        $target = $this->versionByNumber($header, 2);

        if ($source === null || $target === null || $source->id === $target->id) {
            return;
        }

        $eco = EngineeringChangeOrder::query()->firstOrCreate(
            ['company_id' => $companyId, 'eco_number' => 'ECO-2026-0001'],
            [
                'branch_id' => $branch->id,
                'bom_header_id' => $header->id,
                'source_bom_version_id' => $source->id,
                'target_bom_version_id' => $target->id,
                'title' => 'Substitusi Pola Hemat Limbah Rangka Kursi Kayu',
                'change_reason' => EngineeringChangeOrder::CHANGE_REASON_COST_REDUCTION,
                'impact_summary' => 'Pemakaian triplek per unit rangka turun dari 0,50 lembar menjadi 0,45 lembar dengan toleransi limbah 4%.',
                'effective_date' => '2026-04-01',
                'in_flight_wo_policy' => EngineeringChangeOrder::POLICY_KEEP_SNAPSHOT,
                'status' => EngineeringChangeOrder::STATUS_APPLIED,
                'requested_by' => $requester?->id,
                'approved_by' => $approver?->id,
                'applied_by' => $approver?->id,
                'approved_at' => Carbon::parse('2026-03-28 09:30:00'),
                'applied_at' => Carbon::parse('2026-04-01 08:00:00'),
            ],
        );

        $order = $this->inFlightOrder($companyId, (int) $header->finished_product_id);

        if ($order === null) {
            return;
        }

        EngineeringChangeOrderImpact::query()->firstOrCreate(
            [
                'engineering_change_order_id' => $eco->id,
                'production_order_id' => $order->id,
            ],
            [
                'company_id' => $companyId,
                'disposition' => EngineeringChangeOrderImpact::DISPOSITION_KEEP_SNAPSHOT,
                'notes' => 'Snapshot komponen perintah produksi dipertahankan sampai order selesai.',
            ],
        );
    }

    private function seedChairEcos(
        BomHeader $header,
        Branch $branch,
        int $companyId,
        ?User $requester,
        ?User $approver,
    ): void {
        $active = $this->activeVersion($header);
        $approvedTarget = $this->versionByNumber($header, 2);

        if ($active !== null && $approvedTarget !== null && $active->id !== $approvedTarget->id) {
            EngineeringChangeOrder::query()->firstOrCreate(
                ['company_id' => $companyId, 'eco_number' => 'ECO-2026-0002'],
                [
                    'branch_id' => $branch->id,
                    'bom_header_id' => $header->id,
                    'source_bom_version_id' => $active->id,
                    'target_bom_version_id' => $approvedTarget->id,
                    'title' => 'Penambahan Baut Penguat Dudukan Kursi Kerja',
                    'change_reason' => EngineeringChangeOrder::CHANGE_REASON_QUALITY_FIX,
                    'impact_summary' => 'Menambah 0,20 box baut dan mur rangka M8 per unit kursi untuk memperkuat sambungan dudukan dan sandaran.',
                    'effective_date' => Carbon::today()->addDays(21)->format('Y-m-d'),
                    'in_flight_wo_policy' => EngineeringChangeOrder::POLICY_HOLD_FOR_REVIEW,
                    'status' => EngineeringChangeOrder::STATUS_APPROVED,
                    'requested_by' => $requester?->id,
                    'approved_by' => $approver?->id,
                    'approved_at' => Carbon::now()->subDays(2)->setTime(10, 0),
                ],
            );
        }

        $draftSource = $this->activeVersion($header);
        $draftTarget = $this->ensureDraftVersion(
            $header,
            3,
            'Usulan penyesuaian kepadatan busa dudukan kursi kerja.',
            $companyId,
            $requester?->id,
            ['RM-WOOD-102' => ['quantity' => '2.2000', 'waste_percentage' => '2.00']],
        );

        if ($draftSource === null || $draftTarget === null || $draftSource->id === $draftTarget->id) {
            return;
        }

        EngineeringChangeOrder::query()->firstOrCreate(
            ['company_id' => $companyId, 'eco_number' => 'ECO-2026-0004'],
            [
                'branch_id' => $branch->id,
                'bom_header_id' => $header->id,
                'source_bom_version_id' => $draftSource->id,
                'target_bom_version_id' => $draftTarget->id,
                'title' => 'Penyesuaian Kepadatan Busa Dudukan Kursi Kerja',
                'change_reason' => EngineeringChangeOrder::CHANGE_REASON_PROCESS_YIELD,
                'impact_summary' => 'Menaikkan kebutuhan busa dudukan dari 2,00 menjadi 2,20 per unit dengan toleransi limbah 2% untuk kenyamanan pemakaian.',
                'effective_date' => Carbon::today()->addDays(30)->format('Y-m-d'),
                'in_flight_wo_policy' => EngineeringChangeOrder::POLICY_KEEP_SNAPSHOT,
                'status' => EngineeringChangeOrder::STATUS_DRAFT,
                'requested_by' => $requester?->id,
            ],
        );
    }

    private function seedSubmittedDeskEco(
        BomHeader $header,
        Branch $branch,
        int $companyId,
        ?User $requester,
    ): void {
        $source = $this->activeVersion($header);
        $target = $this->ensureDraftVersion(
            $header,
            2,
            'Usulan efisiensi sekrup kayu untuk Meja Kerja Eksekutif.',
            $companyId,
            $requester?->id,
            ['RM-HW-001' => ['quantity' => '1.5000', 'waste_percentage' => '5.00']],
        );

        if ($source === null || $target === null || $source->id === $target->id) {
            return;
        }

        $eco = EngineeringChangeOrder::query()->firstOrCreate(
            ['company_id' => $companyId, 'eco_number' => 'ECO-2026-0003'],
            [
                'branch_id' => $branch->id,
                'bom_header_id' => $header->id,
                'source_bom_version_id' => $source->id,
                'target_bom_version_id' => $target->id,
                'title' => 'Efisiensi Kebutuhan Sekrup Kayu Meja Kerja Eksekutif',
                'change_reason' => EngineeringChangeOrder::CHANGE_REASON_COST_REDUCTION,
                'impact_summary' => 'Menurunkan kebutuhan sekrup kayu per unit meja dari 2,00 box menjadi 1,50 box dan toleransi limbah dari 10% menjadi 5%.',
                'effective_date' => Carbon::today()->addDays(14)->format('Y-m-d'),
                'in_flight_wo_policy' => EngineeringChangeOrder::POLICY_HOLD_FOR_REVIEW,
                'status' => EngineeringChangeOrder::STATUS_SUBMITTED,
                'requested_by' => $requester?->id,
            ],
        );

        $order = $this->inFlightOrder($companyId, (int) $header->finished_product_id);

        if ($order === null) {
            return;
        }

        EngineeringChangeOrderImpact::query()->firstOrCreate(
            [
                'engineering_change_order_id' => $eco->id,
                'production_order_id' => $order->id,
            ],
            [
                'company_id' => $companyId,
                'disposition' => EngineeringChangeOrderImpact::DISPOSITION_HOLD_FOR_REVIEW,
                'notes' => 'Perintah produksi sudah dilepas ke lantai produksi; tahan tinjauan sebelum perubahan komponen diterapkan.',
            ],
        );
    }

    /**
     * @param  array<string, array{quantity: string, waste_percentage: string}>  $overridesByCode
     */
    private function ensureDraftVersion(
        BomHeader $header,
        int $versionNumber,
        string $notes,
        int $companyId,
        ?int $userId,
        array $overridesByCode = [],
    ): ?BomVersion {
        $active = $this->activeVersion($header);

        if ($active === null) {
            return null;
        }

        $version = BomVersion::query()->firstOrCreate(
            ['bom_header_id' => $header->id, 'version_number' => $versionNumber],
            [
                'status' => BomVersion::STATUS_DRAFT,
                'standard_batch_size' => '1.0000',
                'standard_overhead_cost' => (string) $active->standard_overhead_cost,
                'effective_from' => null,
                'effective_to' => null,
                'notes' => $notes,
                'created_by' => $userId,
                'updated_by' => $userId,
            ],
        );

        if ($version->status !== BomVersion::STATUS_DRAFT) {
            return null;
        }

        $lines = $active->lines()->with('rawMaterial:id,code')->get();

        foreach ($lines as $line) {
            $code = (string) ($line->rawMaterial?->code ?? '');
            $override = $overridesByCode[$code] ?? null;

            BillOfMaterial::query()->firstOrCreate(
                [
                    'bom_version_id' => $version->id,
                    'raw_material_id' => $line->raw_material_id,
                ],
                [
                    'company_id' => $companyId,
                    'finished_product_id' => $header->finished_product_id,
                    'quantity' => $override['quantity'] ?? (string) $line->quantity,
                    'waste_percentage' => $override['waste_percentage'] ?? (string) $line->waste_percentage,
                    'unit_id' => $line->unit_id,
                    'sequence' => $line->sequence,
                    'notes' => $override !== null ? 'Penyesuaian kebutuhan komponen pada usulan perubahan.' : null,
                ],
            );
        }

        return $version;
    }

    private function findBomHeader(string $code, int $companyId): ?BomHeader
    {
        return BomHeader::query()
            ->where('code', $code)
            ->where(function ($query) use ($companyId): void {
                $query->where('company_id', $companyId)->orWhereNull('company_id');
            })
            ->first();
    }

    private function versionByNumber(BomHeader $header, int $versionNumber): ?BomVersion
    {
        return BomVersion::query()
            ->where('bom_header_id', $header->id)
            ->where('version_number', $versionNumber)
            ->first();
    }

    private function activeVersion(BomHeader $header): ?BomVersion
    {
        return BomVersion::query()
            ->where('bom_header_id', $header->id)
            ->where('status', BomVersion::STATUS_ACTIVE)
            ->orderByDesc('version_number')
            ->first();
    }

    private function inFlightOrder(int $companyId, int $productId): ?ProductionOrder
    {
        $base = ProductionOrder::query()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->whereIn('status', [
                ProductionOrder::STATUS_IN_PROGRESS,
                ProductionOrder::STATUS_RELEASED,
                ProductionOrder::STATUS_DRAFT,
            ]);

        $priority = (clone $base)
            ->whereIn('status', [ProductionOrder::STATUS_IN_PROGRESS, ProductionOrder::STATUS_RELEASED])
            ->orderBy('planned_start_date')
            ->orderBy('id')
            ->first();

        return $priority
            ?? $base->orderBy('planned_start_date')->orderBy('id')->first();
    }

    private function seedShopFloorMes(int $companyId, Branch $branch, ?User $requester): void
    {
        $activeOrder = $this->orderByNumber('PRD-2026-0002', $companyId);
        $pausedOrder = $this->orderByNumber('PRD-2026-0009', $companyId);
        $completedOrder = $this->orderByNumber('PRD-2026-0007', $companyId);

        $assembly = $this->workCenter('WC-ASSY-01', $companyId);
        $finishing = $this->workCenter('WC-FIN-01', $companyId);
        $shared = $this->workCenter('WC-BRS-01', $companyId);

        $operators = $this->operators();
        $lot = $this->ensureMaterialLot($companyId, $branch, $activeOrder ?? $pausedOrder ?? $completedOrder);

        if ($activeOrder !== null && $assembly !== null) {
            $this->seedActiveSession($activeOrder, $assembly, $operators['active'], $requester, $companyId, $lot);
        }

        if ($pausedOrder !== null && $finishing !== null) {
            $this->seedPausedSession($pausedOrder, $finishing, $operators['paused'], $requester, $companyId, $lot);
        }

        if ($completedOrder !== null && $shared !== null) {
            $this->seedCompletedSession($completedOrder, $shared, $operators['completed'], $requester, $companyId, $lot);
        }
    }

    private function seedActiveSession(
        ProductionOrder $order,
        WorkCenter $workCenter,
        ?Employee $operator,
        ?User $requester,
        int $companyId,
        ?ProductLot $lot,
    ): void {
        $now = Carbon::now()->startOfMinute();
        $startedAt = $now->copy()->subMinutes(90);

        $session = $this->ensureSession(
            self::SESSION_ACTIVE_ULID,
            $order,
            $workCenter,
            $companyId,
            $operator?->id,
            $requester?->id,
            MesWorkSession::STATUS_ACTIVE,
            $startedAt,
            null,
            null,
            4500,
            '8.0000',
            '0.5000',
            'RT-BOM-2026-0001',
        );

        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '7c1f0e8a-2b4d-4c6e-9a10-01a2b3c4d5e1', MesOperationLog::EVENT_START, $startedAt);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '7c1f0e8a-2b4d-4c6e-9a10-01a2b3c4d5e2', MesOperationLog::EVENT_SCAN_MATERIAL, $now->copy()->subMinutes(85), [
            'scanned_gs1_raw' => self::GS1_SCAN_ACTIVE,
            'resolved_product_lot_id' => $lot?->id,
        ]);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '7c1f0e8a-2b4d-4c6e-9a10-01a2b3c4d5e3', MesOperationLog::EVENT_RECORD_OUTPUT, $now->copy()->subMinutes(70), [
            'good_qty' => '5.0000',
        ]);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '7c1f0e8a-2b4d-4c6e-9a10-01a2b3c4d5e4', MesOperationLog::EVENT_PAUSE, $now->copy()->subMinutes(40));
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '7c1f0e8a-2b4d-4c6e-9a10-01a2b3c4d5e5', MesOperationLog::EVENT_RESUME, $now->copy()->subMinutes(25));
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '7c1f0e8a-2b4d-4c6e-9a10-01a2b3c4d5e6', MesOperationLog::EVENT_RECORD_SCRAP, $now->copy()->subMinutes(20), [
            'scrap_qty' => '0.5000',
            'scrap_reason_code' => 'CACAT_JAHIT',
        ]);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '7c1f0e8a-2b4d-4c6e-9a10-01a2b3c4d5e7', MesOperationLog::EVENT_RECORD_OUTPUT, $now->copy()->subMinutes(10), [
            'good_qty' => '3.0000',
        ]);
    }

    private function seedPausedSession(
        ProductionOrder $order,
        WorkCenter $workCenter,
        ?Employee $operator,
        ?User $requester,
        int $companyId,
        ?ProductLot $lot,
    ): void {
        $now = Carbon::now()->startOfMinute();
        $startedAt = $now->copy()->subMinutes(180);
        $pausedAt = $now->copy()->subMinutes(60);

        $session = $this->ensureSession(
            self::SESSION_PAUSED_ULID,
            $order,
            $workCenter,
            $companyId,
            $operator?->id,
            $requester?->id,
            MesWorkSession::STATUS_PAUSED,
            $startedAt,
            $pausedAt,
            null,
            7200,
            '4.0000',
            '0.0000',
            'RT-BOM-2026-0002',
        );

        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '8d2a1f9b-3c5e-4d7f-8b21-02b3c4d5e6f1', MesOperationLog::EVENT_START, $startedAt);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '8d2a1f9b-3c5e-4d7f-8b21-02b3c4d5e6f2', MesOperationLog::EVENT_SCAN_MATERIAL, $startedAt->copy()->addMinutes(10), [
            'scanned_gs1_raw' => self::GS1_SCAN_PAUSED,
            'resolved_product_lot_id' => $lot?->id,
        ]);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '8d2a1f9b-3c5e-4d7f-8b21-02b3c4d5e6f3', MesOperationLog::EVENT_RECORD_OUTPUT, $now->copy()->subMinutes(100), [
            'good_qty' => '4.0000',
        ]);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '8d2a1f9b-3c5e-4d7f-8b21-02b3c4d5e6f4', MesOperationLog::EVENT_PAUSE, $pausedAt);
    }

    private function seedCompletedSession(
        ProductionOrder $order,
        WorkCenter $workCenter,
        ?Employee $operator,
        ?User $requester,
        int $companyId,
        ?ProductLot $lot,
    ): void {
        $startedAt = ($order->actual_start_date ?? Carbon::today()->subDays(3))->copy()->setTime(8, 0);
        $endedAt = ($order->actual_end_date ?? Carbon::today()->subDays(2))->copy()->setTime(15, 30);

        if ($endedAt->lessThanOrEqualTo($startedAt)) {
            $endedAt = $startedAt->copy()->addHours(7);
        }

        $session = $this->ensureSession(
            self::SESSION_COMPLETED_ULID,
            $order,
            $workCenter,
            $companyId,
            $operator?->id,
            $requester?->id,
            MesWorkSession::STATUS_COMPLETED,
            $startedAt,
            null,
            $endedAt,
            max(1, (int) $startedAt->diffInSeconds($endedAt)),
            '10.0000',
            '0.0000',
            'RT-BOM-2026-0003',
        );

        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '9e3b2a0c-4d6f-4e8a-9c32-03c4d5e6f7a1', MesOperationLog::EVENT_START, $startedAt);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '9e3b2a0c-4d6f-4e8a-9c32-03c4d5e6f7a2', MesOperationLog::EVENT_SCAN_MATERIAL, $startedAt->copy()->addMinutes(15), [
            'scanned_gs1_raw' => self::GS1_SCAN_COMPLETED,
            'resolved_product_lot_id' => $lot?->id,
        ]);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '9e3b2a0c-4d6f-4e8a-9c32-03c4d5e6f7a3', MesOperationLog::EVENT_RECORD_OUTPUT, $startedAt->copy()->addHours(4), [
            'good_qty' => '10.0000',
        ]);
        $this->ensureOperationLog($session, $order, $companyId, $operator?->id, $requester?->id, '9e3b2a0c-4d6f-4e8a-9c32-03c4d5e6f7a4', MesOperationLog::EVENT_COMPLETE_ORDER, $endedAt, [
            'good_qty' => '10.0000',
        ]);
    }

    private function ensureSession(
        string $ulid,
        ProductionOrder $order,
        WorkCenter $workCenter,
        int $companyId,
        ?int $operatorId,
        ?int $creatorId,
        string $status,
        Carbon $startedAt,
        ?Carbon $pausedAt,
        ?Carbon $endedAt,
        int $accumulatedActiveSeconds,
        string $reportedGoodQty,
        string $reportedScrapQty,
        ?string $routingCode,
    ): MesWorkSession {
        return MesWorkSession::query()->firstOrCreate(
            ['ulid' => $ulid],
            [
                'company_id' => $companyId,
                'branch_id' => $order->branch_id,
                'production_order_id' => $order->id,
                'bom_routing_operation_id' => $routingCode !== null
                    ? $this->routingOperationId($routingCode, $workCenter->id)
                    : null,
                'work_center_id' => $workCenter->id,
                'operator_employee_id' => $operatorId,
                'status' => $status,
                'started_at' => $startedAt,
                'paused_at' => $pausedAt,
                'ended_at' => $endedAt,
                'accumulated_active_seconds' => $accumulatedActiveSeconds,
                'reported_good_qty' => $reportedGoodQty,
                'reported_scrap_qty' => $reportedScrapQty,
                'created_by' => $creatorId,
            ],
        );
    }

    /**
     * @param  array{good_qty?: string, scrap_qty?: string, scrap_reason_code?: string|null, scanned_gs1_raw?: string|null, resolved_product_lot_id?: int|null}  $attributes
     */
    private function ensureOperationLog(
        MesWorkSession $session,
        ProductionOrder $order,
        int $companyId,
        ?int $operatorId,
        ?int $creatorId,
        string $clientEventUuid,
        string $eventType,
        Carbon $occurredAt,
        array $attributes = [],
    ): MesOperationLog {
        $goodQty = $attributes['good_qty'] ?? '0.0000';
        $scrapQty = $attributes['scrap_qty'] ?? '0.0000';
        $scannedGs1Raw = $attributes['scanned_gs1_raw'] ?? null;

        $canonical = json_encode([
            'production_order_id' => $order->id,
            'work_center_id' => $session->work_center_id,
            'event_type' => $eventType,
            'good_qty' => $goodQty,
            'scrap_qty' => $scrapQty,
            'scanned_gs1_raw' => $scannedGs1Raw,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return MesOperationLog::query()->firstOrCreate(
            ['company_id' => $companyId, 'client_event_uuid' => $clientEventUuid],
            [
                'mes_work_session_id' => $session->id,
                'production_order_id' => $order->id,
                'bom_routing_operation_id' => $session->bom_routing_operation_id,
                'work_center_id' => $session->work_center_id,
                'operator_employee_id' => $operatorId,
                'event_type' => $eventType,
                'payload_hash' => hash('sha256', $canonical),
                'good_qty' => $goodQty,
                'scrap_qty' => $scrapQty,
                'scrap_reason_code' => $attributes['scrap_reason_code'] ?? null,
                'scanned_gs1_raw' => $scannedGs1Raw,
                'resolved_product_lot_id' => $attributes['resolved_product_lot_id'] ?? null,
                'occurred_at' => $occurredAt,
                'created_by' => $creatorId,
            ],
        );
    }

    private function orderByNumber(string $orderNumber, int $companyId): ?ProductionOrder
    {
        return ProductionOrder::query()
            ->where('order_number', $orderNumber)
            ->where(function ($query) use ($companyId): void {
                $query->where('company_id', $companyId)->orWhereNull('company_id');
            })
            ->first();
    }

    private function workCenter(string $code, int $companyId): ?WorkCenter
    {
        return WorkCenter::query()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->where('is_active', true)
            ->first();
    }

    private function routingOperationId(string $routingCode, int $workCenterId): ?int
    {
        $id = BomRoutingOperation::query()
            ->where('work_center_id', $workCenterId)
            ->whereHas('routing', fn ($query) => $query->where('code', $routingCode))
            ->orderBy('sequence')
            ->orderBy('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * @return array{active: ?Employee, paused: ?Employee, completed: ?Employee}
     */
    private function operators(): array
    {
        $preferred = Employee::query()
            ->whereIn('employee_id', ['EMP-000006', 'EMP-000007', 'EMP-000008'])
            ->get()
            ->keyBy('employee_id');

        $fallback = Employee::query()->orderBy('employee_id')->limit(3)->get();

        return [
            'active' => $preferred->get('EMP-000006') ?? $fallback->get(0),
            'paused' => $preferred->get('EMP-000007') ?? $fallback->get(1) ?? $fallback->get(0),
            'completed' => $preferred->get('EMP-000008') ?? $fallback->get(2) ?? $fallback->get(0),
        ];
    }

    private function ensureMaterialLot(int $companyId, Branch $branch, ?ProductionOrder $order): ?ProductLot
    {
        if ($order === null) {
            return null;
        }

        $warehouse = Warehouse::query()
            ->where('branch_id', $branch->id)
            ->where('code', DemoMasterData::WAREHOUSE_PRODUCTION_CODE)
            ->first()
            ?? Warehouse::query()->where('branch_id', $branch->id)->orderBy('id')->first()
            ?? Warehouse::query()->orderBy('id')->first();

        if ($warehouse === null) {
            return null;
        }

        $material = Product::query()->where('code', 'RM-WOOD-102')->first();

        if ($material === null) {
            $materialId = ProductionOrderItem::query()
                ->where('production_order_id', $order->id)
                ->orderBy('id')
                ->value('product_id');

            $material = $materialId !== null ? Product::query()->find($materialId) : null;
        }

        if ($material === null) {
            return null;
        }

        return ProductLot::query()->firstOrCreate(
            [
                'warehouse_id' => $warehouse->id,
                'product_id' => $material->id,
                'lot_number' => self::MATERIAL_LOT_NUMBER,
            ],
            [
                'branch_id' => $branch->id,
                'company_id' => $companyId,
                'manufacture_date' => Carbon::today()->subDays(12)->format('Y-m-d'),
                'expiry_date' => Carbon::today()->addYears(2)->format('Y-m-d'),
                'qty_on_hand' => '180.00',
                'qty_reserved' => '0.00',
                'unit_cost' => (string) $material->cost,
                'status' => ProductLot::STATUS_ACTIVE,
                'notes' => 'Batch busa dudukan kursi dari penerimaan pemasok untuk produksi Desember.',
            ],
        );
    }
};
