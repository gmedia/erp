<?php

namespace App\Actions\Manufacturing;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\MrpRun;
use App\Models\MrpRunLine;
use App\Models\Warehouse;
use App\Services\Manufacturing\BomCycleDetector;
use App\Services\Manufacturing\BomExploderService;
use App\Services\Manufacturing\MrpDemandReader;
use App\Services\Manufacturing\MrpSupplyReader;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Mesin kebutuhan bersih MRP (T4B-PR4, #1096). BCMath murni (skala 4), tanpa cast float.
 *
 * Rumus per (gudang, produk):
 *   gross_demand   = SO terbuka (dikurangi reservasi aktif) + komponen Perintah Produksi terbuka
 *                    + komponen turunan dari kekurangan bersih produk yang akan diproduksi
 *   net_available  = on_hand - reserved + inbound_po + inbound_mo - min_qty
 *   net_shortage   = max(0, gross_demand - net_available)
 *
 * Tidak ada double count: kebutuhan SO yang sudah direservasi tidak dihitung ulang (reservasi sudah
 * mengurangi `net_available`), dan ledakan BOM hanya dari KEKURANGAN BERSIH produk jadi/setengah jadi
 * (Perintah Produksi yang sudah ada tercermin di `inbound_mo` dan kebutuhan komponennya sendiri).
 * Ledakan diulang per tingkat BOM hingga stabil (komponen LANGSUNG per tingkat, BCMath murni). Versi BOM
 * dipilih per (cabang, perusahaan) gudang target, sama dengan `SaveProductionOrderAction::resolveVersion()`.
 * Cakupan gudang selalu dibatasi ke perusahaan aktif / cabang yang diizinkan. Hasil disimpan tidak berubah
 * dalam satu transaksi.
 */
class CalculateMrpPlanAction
{
    private const SCALE = MrpDemandReader::SCALE;

    /** Satu pass per tingkat BOM + pass awal + pass konfirmasi. */
    private const MAX_PASSES = BomCycleDetector::MAX_DEPTH + 2;

    /** @var array<string, array{on_hand: string, reserved: string, inbound_po: string, inbound_mo: string, min: string}> */
    private array $supply = [];

    /** @var array<string, BomVersion|null> */
    private array $versions = [];

    /** @var array<int, array{branch_id: int|null, company_id: int|null}> */
    private array $sites = [];

    private ?int $activeCompanyId = null;

    public function __construct(
        private readonly MrpDemandReader $demand,
        private readonly MrpSupplyReader $supplyReader,
        private readonly BomExploderService $exploder,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    /**
     * @param  array{horizon_date: string, branch_id?: int|null, warehouse_id?: int|null, notes?: string|null}  $data
     * @param  list<int>|null  $allowedBranchIds  cabang yang boleh diakses di perusahaan aktif (null = tanpa perusahaan)
     */
    public function execute(array $data, ?int $userId, ?int $companyId = null, ?array $allowedBranchIds = null): MrpRun
    {
        $horizon = (string) $data['horizon_date'];
        $warehouseId = isset($data['warehouse_id']) ? (int) $data['warehouse_id'] : null;
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;

        if ($warehouseId !== null) {
            $branchId ??= Warehouse::query()->whereKey($warehouseId)->value('branch_id');
        }

        return TransactionRetrier::run(function () use ($data, $horizon, $branchId, $warehouseId, $userId, $companyId, $allowedBranchIds): MrpRun {
            $this->supply = [];
            $this->versions = [];
            $this->sites = [];
            $this->activeCompanyId = $companyId;
            $this->exploder->resetCaches();

            $warehouseIds = $this->warehouseScope($warehouseId, $branchId, $allowedBranchIds);
            $gross = $this->baseDemand($horizon, $warehouseIds);

            foreach ($this->supplyReader->reorderPairs($warehouseIds) as $pair) {
                $gross[MrpSupplyReader::key($pair['warehouse_id'], $pair['product_id'])] ??= $this->emptyRow($pair['warehouse_id'], $pair['product_id']);
            }

            return $this->persist($this->plan($gross, $horizon), $data, $branchId, $warehouseId, $userId, $companyId);
        }, 'concurrency.conflict');
    }

    /**
     * Daftar gudang yang dihitung. TIDAK PERNAH tanpa batas: gudang eksplisit, gudang satu cabang, gudang cabang
     * yang diizinkan di perusahaan aktif, atau (instalasi tanpa perusahaan) seluruh gudang bercabang.
     *
     * @param  list<int>|null  $allowedBranchIds
     * @return list<int>
     */
    private function warehouseScope(?int $warehouseId, ?int $branchId, ?array $allowedBranchIds): array
    {
        if ($warehouseId !== null) {
            return [$warehouseId];
        }

        $query = Warehouse::query()
            ->whereNotNull('branch_id')
            ->when($branchId !== null, fn ($builder) => $builder->where('branch_id', $branchId))
            ->when($allowedBranchIds !== null, fn ($builder) => $builder->whereIn('branch_id', $allowedBranchIds));

        return $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @param  list<int>  $warehouseIds
     * @return array<string, array{warehouse_id: int, product_id: int, so: string, mo: string}>
     */
    private function baseDemand(string $horizon, array $warehouseIds): array
    {
        $rows = [];

        foreach ($this->demand->unreservedSalesOrderDemand($horizon, $warehouseIds) as $entry) {
            $key = MrpSupplyReader::key($entry['warehouse_id'], $entry['product_id']);
            $rows[$key] ??= $this->emptyRow($entry['warehouse_id'], $entry['product_id']);
            $rows[$key]['so'] = bcadd($rows[$key]['so'], $entry['quantity'], self::SCALE);
        }

        foreach ($this->demand->openProductionComponentDemand($horizon, $warehouseIds) as $entry) {
            $key = MrpSupplyReader::key($entry['warehouse_id'], $entry['product_id']);
            $rows[$key] ??= $this->emptyRow($entry['warehouse_id'], $entry['product_id']);
            $rows[$key]['mo'] = bcadd($rows[$key]['mo'], $entry['quantity'], self::SCALE);
        }

        return $rows;
    }

    /**
     * @return array{warehouse_id: int, product_id: int, so: string, mo: string}
     */
    private function emptyRow(int $warehouseId, int $productId): array
    {
        return ['warehouse_id' => $warehouseId, 'product_id' => $productId, 'so' => '0.0000', 'mo' => '0.0000'];
    }

    /**
     * @param  array<string, array{warehouse_id: int, product_id: int, so: string, mo: string}>  $base
     * @return list<array<string, mixed>>
     */
    private function plan(array $base, string $horizon): array
    {
        $derived = [];
        $evaluated = [];
        $converged = false;

        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $evaluated = $this->evaluate($this->merge($base, $derived), $horizon);
            $next = $this->derive($evaluated);

            if ($next === $derived) {
                $converged = true;

                break;
            }

            $derived = $next;
        }

        if (! $converged) {
            // Ledakan tidak stabil dalam batas kedalaman BOM = siklus data lama.
            throw ApiErrorException::translated(422, 'manufacturing.bom_cycle_detected', 'manufacturing.bom_cycle_detected');
        }

        usort($evaluated, fn (array $a, array $b): int => [$a['product_id'], $a['warehouse_id']] <=> [$b['product_id'], $b['warehouse_id']]);

        return $evaluated;
    }

    /**
     * @param  array<string, array{warehouse_id: int, product_id: int, so: string, mo: string}>  $base
     * @param  array<string, array{warehouse_id: int, product_id: int, quantity: string}>  $derived
     * @return array<string, array{warehouse_id: int, product_id: int, so: string, mo: string}>
     */
    private function merge(array $base, array $derived): array
    {
        foreach ($derived as $key => $entry) {
            $base[$key] ??= $this->emptyRow($entry['warehouse_id'], $entry['product_id']);
            $base[$key]['mo'] = bcadd($base[$key]['mo'], $entry['quantity'], self::SCALE);
        }

        ksort($base);

        return $base;
    }

    /**
     * @param  array<string, array{warehouse_id: int, product_id: int, so: string, mo: string}>  $demand
     * @return list<array<string, mixed>>
     */
    private function evaluate(array $demand, string $horizon): array
    {
        $this->loadSupply($demand, $horizon);
        $rows = [];

        foreach ($demand as $key => $entry) {
            $supply = $this->supply[$key];
            $gross = bcadd($entry['so'], $entry['mo'], self::SCALE);

            $available = bcsub($supply['on_hand'], $supply['reserved'], self::SCALE);
            $available = bcadd($available, $supply['inbound_po'], self::SCALE);
            $available = bcadd($available, $supply['inbound_mo'], self::SCALE);
            $available = bcsub($available, $supply['min'], self::SCALE);

            $shortage = bcsub($gross, $available, self::SCALE);
            $shortage = bccomp($shortage, '0', self::SCALE) > 0 ? $shortage : '0.0000';
            $version = bccomp($shortage, '0', self::SCALE) > 0 ? $this->activeVersion($entry['product_id'], $entry['warehouse_id']) : null;

            $rows[] = [
                'warehouse_id' => $entry['warehouse_id'],
                'product_id' => $entry['product_id'],
                'so_gross_demand_qty' => $entry['so'],
                'mo_gross_demand_qty' => $entry['mo'],
                'gross_demand_qty' => $gross,
                'on_hand_qty' => $supply['on_hand'],
                'reserved_qty' => $supply['reserved'],
                'inbound_po_qty' => $supply['inbound_po'],
                'inbound_mo_qty' => $supply['inbound_mo'],
                'min_qty' => $supply['min'],
                'net_available_qty' => $available,
                'net_shortage_qty' => $shortage,
                'recommended_action' => match (true) {
                    bccomp($shortage, '0', self::SCALE) <= 0 => MrpRunLine::ACTION_NONE,
                    $version !== null => MrpRunLine::ACTION_PRODUCTION_ORDER,
                    default => MrpRunLine::ACTION_PURCHASE_REQUEST,
                },
                'bom_version_id' => $version?->id,
            ];
        }

        return $rows;
    }

    /**
     * Kebutuhan komponen turunan dari kekurangan bersih produk yang akan diproduksi (satu tingkat).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array{warehouse_id: int, product_id: int, quantity: string}>
     */
    private function derive(array $rows): array
    {
        $derived = [];

        foreach ($rows as $row) {
            if ($row['recommended_action'] !== MrpRunLine::ACTION_PRODUCTION_ORDER) {
                continue;
            }

            $version = $this->activeVersion((int) $row['product_id'], (int) $row['warehouse_id']);

            if ($version === null) {
                continue;
            }

            foreach ($this->exploder->directComponentsFor($version, (string) $row['net_shortage_qty']) as $component) {
                $key = MrpSupplyReader::key((int) $row['warehouse_id'], $component['product_id']);
                $derived[$key] ??= ['warehouse_id' => (int) $row['warehouse_id'], 'product_id' => $component['product_id'], 'quantity' => '0.0000'];
                $derived[$key]['quantity'] = bcadd($derived[$key]['quantity'], $component['quantity'], self::SCALE);
            }
        }

        ksort($derived);

        return $derived;
    }

    /**
     * @param  array<string, array{warehouse_id: int, product_id: int, so: string, mo: string}>  $demand
     */
    private function loadSupply(array $demand, string $horizon): void
    {
        $missing = [];

        foreach ($demand as $key => $entry) {
            if (! isset($this->supply[$key])) {
                $missing[] = ['warehouse_id' => $entry['warehouse_id'], 'product_id' => $entry['product_id']];
            }
        }

        $this->supply = [...$this->supply, ...$this->supplyReader->snapshot($missing, $horizon)];
    }

    private function activeVersion(int $productId, int $warehouseId): ?BomVersion
    {
        $site = $this->site($warehouseId);
        $key = $productId . ':' . ($site['branch_id'] ?? '-') . ':' . ($site['company_id'] ?? '-');

        if (! array_key_exists($key, $this->versions)) {
            $this->versions[$key] = $this->exploder->activeVersionForProduct($productId, true, $site['branch_id'], $site['company_id']);
        }

        return $this->versions[$key];
    }

    /**
     * Cabang + perusahaan gudang target (untuk memilih BOM yang sah bagi gudang itu).
     *
     * @return array{branch_id: int|null, company_id: int|null}
     */
    private function site(int $warehouseId): array
    {
        if (! isset($this->sites[$warehouseId])) {
            $branchId = Warehouse::query()->whereKey($warehouseId)->value('branch_id');
            $companyId = $branchId !== null ? Branch::query()->whereKey($branchId)->value('company_id') : null;
            $companyId ??= $this->activeCompanyId;

            $this->sites[$warehouseId] = [
                'branch_id' => $branchId !== null ? (int) $branchId : null,
                'company_id' => $companyId !== null ? (int) $companyId : null,
            ];
        }

        return $this->sites[$warehouseId];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $data
     */
    private function persist(array $rows, array $data, ?int $branchId, ?int $warehouseId, ?int $userId, ?int $activeCompanyId): MrpRun
    {
        $branchCompanyId = $branchId !== null ? Branch::query()->whereKey($branchId)->value('company_id') : null;
        $companyId = $branchCompanyId !== null ? (int) $branchCompanyId : $activeCompanyId;
        $shortages = count(array_filter($rows, fn (array $row): bool => $row['recommended_action'] !== MrpRunLine::ACTION_NONE));

        $run = MrpRun::query()->create([
            'run_number' => $this->numbers->execute(
                documentType: MrpRun::DOCUMENT_TYPE,
                prefix: MrpRun::DOCUMENT_PREFIX,
                branchId: $branchId,
                date: Carbon::today(),
                companyId: $companyId,
                existingModel: MrpRun::class,
                numberColumn: 'run_number',
            ),
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'horizon_date' => (string) $data['horizon_date'],
            'status' => MrpRun::STATUS_COMPLETED,
            'total_items_analyzed' => count($rows),
            'shortage_items_count' => $shortages,
            'notes' => $data['notes'] ?? null,
            'created_by' => $userId,
        ]);

        foreach ($rows as $row) {
            $run->lines()->create($row);
        }

        return $run;
    }
}
