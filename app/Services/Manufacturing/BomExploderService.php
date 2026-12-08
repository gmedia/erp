<?php

namespace App\Services\Manufacturing;

use App\Exceptions\ApiErrorException;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Support\Company\CompanyQueryScope;

/**
 * Ledakan BOM multi-level dengan penyesuaian waste dan biaya material (T4B-PR2, #1080).
 *
 * Semua hitungan memakai BCMath (string), tanpa cast float. Presisi antara 8 digit; keluaran dibulatkan
 * setengah ke atas: kuantitas 4 digit, biaya 2 digit.
 *
 * Rumus per baris untuk target produksi Q pada versi dengan hasil Y:
 *   required_qty = quantity * (1 + waste_percentage / 100) * Q / Y
 * Komponen yang punya BOM aktif sendiri (barang setengah jadi) diledakkan rekursif dengan Q = required_qty;
 * komponen tanpa BOM aktif menjadi daun dan masuk agregat bahan baku.
 *
 * Biaya satuan: `average_cost_after` pada stock_movements terbaru (per gudang bila diberikan), fallback
 * `products.cost`.
 */
class BomExploderService
{
    private const WORK_SCALE = 8;

    /** @var array<string, string> */
    private array $unitCostCache = [];

    /** @var array<string, BomVersion|null> */
    private array $activeVersionCache = [];

    /** @var array<int, array{finished?: int, lines?: list<BillOfMaterial>}> */
    private array $componentLineCache = [];

    /** Cabang yang diizinkan; bila terisi, biaya hanya dibaca dari gudang cabang tersebut. */
    private ?int $scopedBranchId = null;

    /** Perusahaan aktif; bila terisi, BOM aktif komponen & biaya stok hanya dibaca dari perusahaan tersebut. */
    private ?int $companyId = null;

    /**
     * @return array{
     *     bom: array<string, mixed>,
     *     quantity: string,
     *     tree: list<array<string, mixed>>,
     *     raw_materials: list<array<string, mixed>>,
     *     total_material_cost: string,
     *     overhead_cost: string,
     *     total_cost: string
     * }
     *
     * @throws ApiErrorException 422 untuk versi/siklus/kedalaman tidak valid
     */
    public function explode(BomHeader $header, string $quantity, ?BomVersion $version = null, ?int $warehouseId = null, ?int $scopedBranchId = null, ?int $companyId = null): array
    {
        $this->unitCostCache = [];
        $this->activeVersionCache = [];
        $this->scopedBranchId = $scopedBranchId;
        $this->companyId = $companyId;
        $version ??= $this->activeVersionOf($header);

        if ($version === null || $version->bom_header_id !== $header->id) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_no_active_version', 'manufacturing.bom_no_active_version');
        }

        $aggregate = [];
        $tree = $this->explodeVersion($version, $this->normalize($quantity), $warehouseId, [(int) $header->finished_product_id => true], 1, $aggregate);

        $materials = [];
        $total = '0';

        foreach ($aggregate as $row) {
            $cost = bcmul($row['quantity'], $row['unit_cost'], self::WORK_SCALE);
            $total = bcadd($total, $cost, self::WORK_SCALE);
            $materials[] = [
                'product_id' => $row['product_id'],
                'product_code' => $row['product_code'],
                'product_name' => $row['product_name'],
                'unit_id' => $row['unit_id'],
                'required_quantity' => $this->roundQuantity($row['quantity']),
                'unit_cost' => $this->roundMoney($row['unit_cost']),
                'material_cost' => $this->roundMoney($cost),
            ];
        }

        $batchSize = $this->normalize((string) $version->standard_batch_size);
        $overhead = bccomp($batchSize, '0', self::WORK_SCALE) > 0
            ? bcdiv(bcmul($this->normalize((string) $version->standard_overhead_cost), $this->normalize($quantity), self::WORK_SCALE), $batchSize, self::WORK_SCALE)
            : '0';

        usort($materials, fn (array $a, array $b): int => strcmp($a['product_code'], $b['product_code']));

        return [
            'bom' => [
                'ulid' => $header->ulid,
                'code' => $header->code,
                'name' => $header->name,
                'finished_product_id' => $header->finished_product_id,
                'version_ulid' => $version->ulid,
                'version_number' => $version->version_number,
                'standard_batch_size' => $this->roundQuantity($batchSize),
                'standard_overhead_cost' => $this->roundMoney($this->normalize((string) $version->standard_overhead_cost)),
            ],
            'quantity' => $this->roundQuantity($this->normalize($quantity)),
            'tree' => $tree,
            'raw_materials' => $materials,
            'total_material_cost' => $this->roundMoney($total),
            'overhead_cost' => $this->roundMoney($overhead),
            'total_cost' => $this->roundMoney(bcadd($total, $overhead, self::WORK_SCALE)),
        ];
    }

    public function activeVersionOf(BomHeader $header): ?BomVersion
    {
        return BomVersion::query()
            ->where('bom_header_id', $header->id)
            ->where('status', BomVersion::STATUS_ACTIVE)
            ->first();
    }

    /**
     * Versi BOM aktif sebuah produk. Tanpa `$scoped` (BOM Controller / ledakan umum) header mana pun dipakai;
     * dengan `$scoped` hanya header milik cabang/perusahaan target (atau header umum tanpa cabang/perusahaan)
     * yang dipertimbangkan, header khusus cabang diprioritaskan. Aturan sama dengan
     * `SaveProductionOrderAction::resolveVersion()`. Tanpa `$scoped` tetapi dengan perusahaan aktif pada
     * `explode()`, header dibatasi ke perusahaan tersebut (`CompanyQueryScope`, T4D-PR3b #1121).
     */
    public function activeVersionForProduct(int $productId, bool $scoped = false, ?int $branchId = null, ?int $companyId = null): ?BomVersion
    {
        $key = $productId . ':' . ($scoped ? ($branchId ?? '-') . ':' . ($companyId ?? '-') : '*:' . ($this->companyId ?? '-'));

        if (array_key_exists($key, $this->activeVersionCache)) {
            return $this->activeVersionCache[$key];
        }

        $header = BomHeader::query()
            ->where('finished_product_id', $productId)
            ->where('is_active', true)
            ->whereHas('versions', fn ($query) => $query->where('status', BomVersion::STATUS_ACTIVE))
            ->when($scoped, function ($query) use ($branchId, $companyId): void {
                $query->where(fn ($inner) => $inner->whereNull('branch_id')->when($branchId !== null, fn ($branch) => $branch->orWhere('branch_id', $branchId)))
                    ->where(fn ($inner) => $inner->whereNull('company_id')->when($companyId !== null, fn ($company) => $company->orWhere('company_id', $companyId)));
            })
            ->when(! $scoped, fn ($query) => CompanyQueryScope::apply($query, $this->companyId))
            ->when($scoped, fn ($query) => $query->orderByRaw('branch_id IS NULL'))
            ->orderBy('id')
            ->first();

        return $this->activeVersionCache[$key] = $header instanceof BomHeader
            ? BomVersion::query()->where('bom_header_id', $header->id)->where('status', BomVersion::STATUS_ACTIVE)->orderBy('id')->first()
            : null;
    }

    /**
     * Kebutuhan komponen LANGSUNG (satu tingkat) untuk target produksi Q: `qty x (1 + waste/100) x Q / hasil`.
     * BCMath murni, kuantitas dibulatkan 4 digit. Sub-assembly TIDAK diledakkan (tiap tingkat punya Perintah
     * Produksinya sendiri), sehingga tidak ada penghitungan ganda bahan baku daun.
     *
     * @return list<array{product_id: int, unit_id: int, quantity: string, waste_percentage: string}>
     *
     * @throws ApiErrorException 422 untuk hasil batch tidak valid atau komponen yang merujuk produk jadinya sendiri
     */
    public function directComponentsFor(BomVersion $version, string $targetQuantity): array
    {
        $yield = $this->normalize((string) $version->standard_batch_size);

        if (bccomp($yield, '0', self::WORK_SCALE) <= 0) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_invalid_yield', 'manufacturing.bom_invalid_yield');
        }

        $finishedProductId = $this->componentLineCache[$version->id]['finished'] ??= (int) BomHeader::query()->whereKey($version->bom_header_id)->value('finished_product_id');
        $lines = $this->componentLineCache[$version->id]['lines'] ??= BillOfMaterial::query()
            ->where('bom_version_id', $version->id)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get(['raw_material_id', 'unit_id', 'quantity', 'waste_percentage'])
            ->all();

        $target = $this->normalize($targetQuantity);
        $components = [];

        foreach ($lines as $line) {
            if ((int) $line->raw_material_id === $finishedProductId) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_cycle_detected', 'manufacturing.bom_cycle_detected');
            }

            $waste = $this->normalize((string) $line->waste_percentage);
            $factor = bcadd('1', bcdiv($waste, '100', self::WORK_SCALE), self::WORK_SCALE);
            $perYield = bcmul($this->normalize((string) $line->quantity), $factor, self::WORK_SCALE);
            $required = bcdiv(bcmul($perYield, $target, self::WORK_SCALE), $yield, self::WORK_SCALE);

            $components[] = [
                'product_id' => (int) $line->raw_material_id,
                'unit_id' => $line->unit_id,
                'quantity' => $this->roundQuantity($required),
                'waste_percentage' => $this->roundQuantity($waste, 2),
            ];
        }

        return $components;
    }

    /**
     * Buang seluruh cache (biaya, versi aktif, baris komponen) agar satu perhitungan tidak membaca data basi.
     */
    public function resetCaches(): void
    {
        $this->unitCostCache = [];
        $this->activeVersionCache = [];
        $this->componentLineCache = [];
    }

    /**
     * @param  array<int, true>  $path  produk yang sedang diledakkan (deteksi siklus data lama)
     * @param  array<int, array<string, mixed>>  $aggregate
     * @param  string  $subtotal  total biaya presisi penuh seluruh daun di bawah versi ini (output)
     * @return list<array<string, mixed>>
     */
    private function explodeVersion(BomVersion $version, string $quantity, ?int $warehouseId, array $path, int $depth, array &$aggregate, string &$subtotal = '0'): array
    {
        if ($depth > BomCycleDetector::MAX_DEPTH) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_depth_exceeded', 'manufacturing.bom_depth_exceeded', ['max' => BomCycleDetector::MAX_DEPTH]);
        }

        $yield = $this->normalize((string) $version->standard_batch_size);

        if (bccomp($yield, '0', self::WORK_SCALE) <= 0) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_invalid_yield', 'manufacturing.bom_invalid_yield');
        }

        $nodes = [];
        $subtotal = '0';

        $lines = BillOfMaterial::query()
            ->where('bom_version_id', $version->id)
            ->with(['rawMaterial', 'unit'])
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            $component = $line->rawMaterial;
            $componentId = (int) $line->raw_material_id;

            if (isset($path[$componentId])) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_cycle_detected', 'manufacturing.bom_cycle_detected');
            }

            $wasteFactor = bcadd('1', bcdiv($this->normalize((string) $line->waste_percentage), '100', self::WORK_SCALE), self::WORK_SCALE);
            $perYield = bcmul($this->normalize((string) $line->quantity), $wasteFactor, self::WORK_SCALE);
            $required = bcdiv(bcmul($perYield, $quantity, self::WORK_SCALE), $yield, self::WORK_SCALE);

            $node = [
                'product_id' => $componentId,
                'product_code' => $component->code,
                'product_name' => $component->name,
                'unit_id' => $line->unit_id,
                'level' => $depth,
                'base_quantity' => $this->roundQuantity($this->normalize((string) $line->quantity)),
                'waste_percentage' => $this->roundQuantity($this->normalize((string) $line->waste_percentage), 2),
                'required_quantity' => $this->roundQuantity($required),
                'is_sub_assembly' => false,
                'children' => [],
            ];

            $childVersion = $this->activeVersionForProduct($componentId);

            if ($childVersion !== null) {
                $childCost = '0';
                $children = $this->explodeVersion($childVersion, $required, $warehouseId, $path + [$componentId => true], $depth + 1, $aggregate, $childCost);

                $node['is_sub_assembly'] = true;
                $node['children'] = $children;
                $node['unit_cost'] = null;
                $node['material_cost'] = $this->roundMoney($childCost);
                $subtotal = bcadd($subtotal, $childCost, self::WORK_SCALE);
            } else {
                $unitCost = $this->unitCost($component, $warehouseId);
                $cost = bcmul($required, $unitCost, self::WORK_SCALE);

                $node['unit_cost'] = $this->roundMoney($unitCost);
                $node['material_cost'] = $this->roundMoney($cost);
                $subtotal = bcadd($subtotal, $cost, self::WORK_SCALE);

                $aggregate[$componentId] ??= [
                    'product_id' => $componentId,
                    'product_code' => $component->code,
                    'product_name' => $component->name,
                    'unit_id' => $line->unit_id,
                    'quantity' => '0',
                    'unit_cost' => $unitCost,
                ];
                $aggregate[$componentId]['quantity'] = bcadd($aggregate[$componentId]['quantity'], $required, self::WORK_SCALE);
            }

            $nodes[] = $node;
        }

        return $nodes;
    }

    private function unitCost(Product $product, ?int $warehouseId): string
    {
        $key = $product->id . ':' . ($warehouseId ?? '*');

        if (isset($this->unitCostCache[$key])) {
            return $this->unitCostCache[$key];
        }

        $movementCost = $this->latestAverageCost($product->id, $warehouseId);

        if ($movementCost === null && $warehouseId !== null) {
            $movementCost = $this->latestAverageCost($product->id, null);
        }

        return $this->unitCostCache[$key] = $this->normalize((string) ($movementCost ?? $product->cost ?? '0'));
    }

    private function latestAverageCost(int $productId, ?int $warehouseId): ?string
    {
        $value = StockMovement::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->companyId))
            ->where('product_id', $productId)
            ->whereNotNull('average_cost_after')
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->when($warehouseId === null && $this->scopedBranchId !== null, fn ($query) => $query->whereIn(
                'warehouse_id',
                Warehouse::query()->where('branch_id', $this->scopedBranchId)->select('id'),
            ))
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('average_cost_after');

        return $value === null ? null : (string) $value;
    }

    /**
     * Pastikan string desimal bersih untuk BCMath (tanpa spasi, tanda plus, atau notasi ilmiah).
     */
    private function normalize(string $value): string
    {
        $value = trim($value);

        return preg_match('/\A\d+(\.\d+)?\z/', $value) === 1 ? $value : '0';
    }

    private function roundQuantity(string $value, int $scale = 4): string
    {
        return bcadd($value, '0.' . str_repeat('0', $scale) . '5', $scale);
    }

    private function roundMoney(string $value): string
    {
        return bcadd($value, '0.005', 2);
    }
}
