<?php

namespace App\Actions\Manufacturing;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\BomVersion;
use App\Models\MrpRun;
use App\Models\MrpRunLine;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Warehouse;
use App\Services\Manufacturing\BomExploderService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Hasilkan rekomendasi MRP sebagai DRAF saja (T4B-PR4, #1096).
 *
 * - Baris kekurangan (`net_shortage_qty > 0`) yang belum punya dokumen hasil diproses; baris yang sudah
 *   punya `generated_*_id` dilewati sehingga eksekusi ulang idempoten (tidak ada PR/MO ganda).
 * - `purchase_request` -> satu PR draf per cabang (item digabung per produk). Tidak pernah diajukan/disetujui.
 * - `production_order` -> satu Perintah Produksi draf per baris dengan versi BOM aktif (nomor `PRD`, item = komponen
 *   LANGSUNG satu tingkat; sub-assembly punya Perintah Produksi sendiri sehingga bahan baku daun tidak tergandakan).
 *   Tidak pernah dirilis/disetujui.
 * - Kuantitas dokumen dibulatkan ke atas ke 2 desimal (skema kolom dokumen) agar kekurangan tertutup penuh.
 * - Seluruhnya dalam satu transaksi dengan `lockForUpdate` pada run dan barisnya.
 */
class GenerateMrpRecommendationsAction
{
    private const ROUND_UP_OFFSET = '0.0099';

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly SaveProductionOrderAction $productionOrders,
        private readonly BomExploderService $exploder,
    ) {}

    /**
     * @param  list<int>|null  $lineIds  null = seluruh baris kekurangan
     */
    public function execute(MrpRun $run, ?array $lineIds, ?int $userId): MrpRun
    {
        return TransactionRetrier::run(function () use ($run, $lineIds, $userId): MrpRun {
            /** @var MrpRun $locked */
            $locked = MrpRun::query()->lockForUpdate()->findOrFail($run->id);

            $lines = MrpRunLine::query()
                ->where('mrp_run_id', $locked->id)
                ->when($lineIds !== null, fn ($query) => $query->whereIn('id', $lineIds))
                ->where('net_shortage_qty', '>', 0)
                ->whereNull('generated_purchase_request_id')
                ->whereNull('generated_production_order_id')
                ->whereIn('recommended_action', [MrpRunLine::ACTION_PURCHASE_REQUEST, MrpRunLine::ACTION_PRODUCTION_ORDER])
                ->with(['product', 'warehouse'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $createdRequests = $this->generatePurchaseRequests($locked, $lines->where('recommended_action', MrpRunLine::ACTION_PURCHASE_REQUEST), $userId);
            $createdOrders = $this->generateProductionOrders($locked, $lines->where('recommended_action', MrpRunLine::ACTION_PRODUCTION_ORDER));

            if ($createdRequests + $createdOrders > 0) {
                $locked->forceFill([
                    'status' => MrpRun::STATUS_RECOMMENDATIONS_GENERATED,
                    'generated_pr_count' => $locked->generated_pr_count + $createdRequests,
                    'generated_mo_count' => $locked->generated_mo_count + $createdOrders,
                ])->save();
            }

            return $locked;
        }, 'concurrency.conflict');
    }

    /**
     * @param  Collection<int, MrpRunLine>  $lines
     * @return int jumlah PR draf yang dibuat
     */
    private function generatePurchaseRequests(MrpRun $run, Collection $lines, ?int $userId): int
    {
        $created = 0;

        foreach ($lines->groupBy(fn (MrpRunLine $line): int => $this->branchIdFor($run, $line)) as $branchId => $branchLines) {
            $request = $this->createPurchaseRequest($run, (int) $branchId, $userId);
            $totals = [];

            foreach ($branchLines as $line) {
                $totals[$line->product_id] = bcadd($totals[$line->product_id] ?? '0', (string) $line->net_shortage_qty, 4);
                $line->forceFill(['generated_purchase_request_id' => $request->id])->save();
            }

            $this->createItems($request, $branchLines, $totals);
            $created++;
        }

        return $created;
    }

    private function createPurchaseRequest(MrpRun $run, int $branchId, ?int $userId): PurchaseRequest
    {
        $today = Carbon::today();

        $request = PurchaseRequest::query()->create([
            'branch_id' => $branchId,
            'request_date' => $today,
            'priority' => 'normal',
            'status' => PurchaseRequest::STATUS_DRAFT,
            'notes' => 'MRP ' . $run->run_number,
            'created_by' => $userId,
        ]);

        $request->update([
            'pr_number' => $this->numbers->execute(
                documentType: 'purchase_request',
                prefix: 'PR',
                branchId: $branchId,
                date: $today,
                companyId: $request->company_id,
                existingModel: PurchaseRequest::class,
                numberColumn: 'pr_number',
            ),
        ]);

        return $request;
    }

    /**
     * @param  Collection<int, MrpRunLine>  $lines
     * @param  array<int, string>  $totals  kekurangan per produk (4 desimal)
     */
    private function createItems(PurchaseRequest $request, Collection $lines, array $totals): void
    {
        $estimated = '0';

        foreach ($totals as $productId => $shortage) {
            /** @var MrpRunLine $line */
            $line = $lines->firstWhere('product_id', $productId);
            $quantity = bcadd($shortage, self::ROUND_UP_OFFSET, 2);
            $price = bcadd((string) ($line->product->cost ?? '0'), '0', 2);
            $total = bcmul($quantity, $price, 2);

            PurchaseRequestItem::query()->create([
                'purchase_request_id' => $request->id,
                'product_id' => $productId,
                'unit_id' => $line->product->unit_id,
                'quantity' => $quantity,
                'quantity_ordered' => '0',
                'estimated_unit_price' => $price,
                'estimated_total' => $total,
                'notes' => 'MRP ' . $line->warehouse->name,
            ]);

            $estimated = bcadd($estimated, $total, 2);
        }

        $request->update(['estimated_amount' => $estimated]);
    }

    /**
     * @param  Collection<int, MrpRunLine>  $lines
     * @return int jumlah Perintah Produksi draf yang dibuat
     */
    private function generateProductionOrders(MrpRun $run, Collection $lines): int
    {
        foreach ($lines as $line) {
            $quantity = bcadd((string) $line->net_shortage_qty, self::ROUND_UP_OFFSET, 2);
            $version = BomVersion::query()->findOrFail($line->bom_version_id);

            // Item = komponen LANGSUNG (satu tingkat). Sub-assembly punya Perintah Produksinya sendiri dari baris
            // MRP-nya; meratakan bahan baku daun di sini akan menggandakan kebutuhan bahan baku.
            $items = array_map(fn (array $component): array => [
                'product_id' => $component['product_id'],
                'unit_id' => $component['unit_id'],
                'quantity_planned' => $component['quantity'],
                'waste_percentage' => $component['waste_percentage'],
                'warehouse_id' => $line->warehouse_id,
            ], $this->exploder->directComponentsFor($version, $quantity));

            $order = $this->productionOrders->create([
                'product_id' => $line->product_id,
                'quantity' => $quantity,
                'bom_version_id' => $line->bom_version_id,
                'source_warehouse_id' => $line->warehouse_id,
                'target_warehouse_id' => $line->warehouse_id,
                'planned_start_date' => Carbon::today()->toDateString(),
                'notes' => 'MRP ' . $run->run_number,
                'items' => $items,
            ], $this->branchIdFor($run, $line));

            $line->forceFill(['generated_production_order_id' => $order->id])->save();
        }

        return $lines->count();
    }

    private function branchIdFor(MrpRun $run, MrpRunLine $line): int
    {
        $branchId = Warehouse::query()->whereKey($line->warehouse_id)->value('branch_id') ?? $run->branch_id;

        return $branchId !== null
            ? (int) $branchId
            : throw ApiErrorException::translated(422, 'manufacturing.mrp_branch_required', 'manufacturing.mrp_branch_required');
    }
}
