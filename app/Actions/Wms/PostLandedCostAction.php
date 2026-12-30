<?php

namespace App\Actions\Wms;

use App\Actions\AccountingPosting\PostLandedCostJournalAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\FiscalYear;
use App\Models\GoodsReceiptItem;
use App\Models\LandedCost;
use App\Models\LandedCostAllocation;
use App\Models\StockMovement;
use App\Services\StockPostingService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Posting landed cost `draft -> posted` (T2B-PR7, #1015).
 *
 * Satu transaksi, urutan kunci: landed_costs (lock) -> alokasi -> stok (average cost) -> jurnal.
 *
 *   1. Kunci baris LandedCost; guard draft, GR terkonfirmasi, minimal satu biaya, periode terbuka.
 *   2. Alokasikan `base_total_cost` ke baris GR secara proporsional (value | quantity | equal),
 *      scale 2 BCMath; baris terakhir menyerap selisih pembulatan agar SUM = base_total_cost.
 *   3. Pecah tiap alokasi menjadi bagian persediaan (masih di gudang) dan HPP (sudah terjual),
 *      berdasarkan saldo kuantitas berjalan produk+gudang.
 *   4. Posting movement nilai `landed_cost_adjustment` (StockPostingService) dan jurnal GL.
 */
class PostLandedCostAction
{
    private const SCALE = 2;

    private const RATE_SCALE = 6;

    public function __construct(
        private readonly StockPostingService $stockPosting,
        private readonly PostLandedCostJournalAction $journal,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
    ) {}

    public function execute(LandedCost $landedCost, ?int $postedBy = null): LandedCost
    {
        return TransactionRetrier::run(function () use ($landedCost, $postedBy): LandedCost {
            /** @var LandedCost $locked */
            $locked = LandedCost::query()->whereKey($landedCost->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== LandedCost::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'wms.landed_cost_not_draft', 'wms.landed_cost_not_draft');
            }

            $locked->loadMissing('goodsReceipt');

            if ($locked->goodsReceipt?->status !== 'confirmed') {
                throw ApiErrorException::translated(422, 'wms.landed_cost_gr_not_confirmed', 'wms.landed_cost_gr_not_confirmed');
            }

            $locked->loadMissing('lines');

            if (! $locked->lines->contains(fn ($line): bool => bccomp((string) $line->base_amount, '0', self::SCALE) > 0)) {
                throw ApiErrorException::translated(422, 'wms.landed_cost_empty_lines', 'wms.landed_cost_empty_lines');
            }

            $this->assertPeriodOpen($locked->cost_date, $locked->company_id, $locked->branch_id);

            $items = GoodsReceiptItem::query()
                ->where('goods_receipt_id', $locked->goods_receipt_id)
                ->where('quantity_accepted', '>', 0)
                ->orderBy('id')
                ->get();

            if ($items->isEmpty()) {
                throw ApiErrorException::translated(422, 'wms.landed_cost_no_gr_items', 'wms.landed_cost_no_gr_items');
            }

            $warehouseId = (int) $locked->goodsReceipt->warehouse_id;
            // Total alokasi diturunkan dari baris (bukan header) agar debit GL alokasi selalu sama dengan kredit GL baris.
            $totalCost = $locked->lines->reduce(
                fn (string $carry, $line): string => bcadd($carry, (string) $line->base_amount, self::SCALE),
                '0.00',
            );
            $allocated = $this->allocate($items, $totalCost, (string) $locked->allocation_method);

            $locked->allocations()->delete();

            // Pool saldo berjalan per produk+gudang: satu GR bisa memuat beberapa baris dengan kunci sama.
            $availableByKey = [];

            foreach ($items as $index => $item) {
                /** @var GoodsReceiptItem $item */
                $key = "{$item->product_id}:{$warehouseId}";
                $availableByKey[$key] ??= $this->onHandQuantity((int) $item->product_id, $warehouseId);

                $split = $this->splitAllocation(
                    allocatedAmount: $allocated[$index],
                    originalQty: $item->toStockQuantity((string) $item->quantity_accepted),
                    onHandQty: $availableByKey[$key],
                );

                $availableByKey[$key] = bcsub($availableByKey[$key], $split['remaining_qty'], self::SCALE);

                LandedCostAllocation::query()->create([
                    'landed_cost_id' => $locked->id,
                    'goods_receipt_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'warehouse_id' => $warehouseId,
                    'original_qty' => $item->toStockQuantity((string) $item->quantity_accepted),
                    'remaining_qty_at_post' => $split['remaining_qty'],
                    'allocated_amount' => $allocated[$index],
                    'inventory_amount' => $split['inventory_amount'],
                    'cogs_amount' => $split['cogs_amount'],
                    'unit_cost_delta' => $split['unit_cost_delta'],
                ]);
            }

            $locked->load('allocations');

            $this->stockPosting->postLandedCost($locked);
            $this->journal->execute($locked);

            $locked->forceFill([
                'status' => LandedCost::STATUS_POSTED,
                'posted_by' => $postedBy ?? Auth::id(),
                'posted_at' => Carbon::now(),
            ])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * Pembagian `total` ke setiap baris berdasarkan bobot metode. Presisi scale 2; baris terakhir
     * menyerap selisih pembulatan sehingga jumlah hasil persis sama dengan total.
     *
     * @param  Collection<int, GoodsReceiptItem>  $items
     * @return list<string>
     */
    private function allocate($items, string $total, string $method): array
    {
        $weights = $this->weights($items, $method);
        $weightSum = array_reduce($weights, fn (string $carry, string $weight): string => bcadd($carry, $weight, self::RATE_SCALE), '0');

        if (bccomp($weightSum, '0', self::RATE_SCALE) <= 0) {
            $weights = array_map(fn (): string => '1', $weights);
            $weightSum = (string) count($weights);
        }

        $allocations = [];
        $running = '0';
        $lastIndex = count($weights) - 1;

        foreach ($weights as $index => $weight) {
            if ($index === $lastIndex) {
                $share = bcsub($total, $running, self::SCALE);
            } else {
                $share = bcdiv(bcmul($total, $weight, self::RATE_SCALE), $weightSum, self::SCALE);
                $running = bcadd($running, $share, self::SCALE);
            }

            $allocations[] = $share;
        }

        return $allocations;
    }

    /**
     * Bobot per baris GR. `value` = qty x harga; bila total nilai nol, jatuh ke kuantitas.
     *
     * @param  Collection<int, GoodsReceiptItem>  $items
     * @return list<string>
     */
    private function weights($items, string $method): array
    {
        if ($method === LandedCost::METHOD_EQUAL) {
            return array_fill(0, $items->count(), '1');
        }

        if ($method === LandedCost::METHOD_VALUE) {
            $values = $items->map(fn (GoodsReceiptItem $item): string => bcmul(
                (string) $item->quantity_accepted,
                (string) $item->unit_price,
                self::RATE_SCALE,
            ))->all();

            if (array_sum(array_map('floatval', $values)) > 0) {
                return $values;
            }
        }

        return $items->map(fn (GoodsReceiptItem $item): string => $item->toStockQuantity((string) $item->quantity_accepted))->all();
    }

    /**
     * Saldo kuantitas terkini produk+gudang (balance_after movement terakhir), tidak pernah negatif.
     */
    private function onHandQuantity(int $productId, int $warehouseId): string
    {
        $balance = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('balance_after');

        $onHand = (string) ($balance ?? '0');

        return bccomp($onHand, '0', self::SCALE) > 0 ? bcadd($onHand, '0', self::SCALE) : '0.00';
    }

    /**
     * Pecah satu alokasi menjadi bagian persediaan dan HPP, serta delta unit cost bagian persediaan.
     *
     * @return array{remaining_qty: string, inventory_amount: string, cogs_amount: string, unit_cost_delta: string}
     */
    private function splitAllocation(string $allocatedAmount, string $originalQty, string $onHandQty): array
    {
        $remainingQty = bccomp($onHandQty, $originalQty, self::SCALE) > 0
            ? bcadd($originalQty, '0', self::SCALE)
            : bcadd($onHandQty, '0', self::SCALE);

        if (bccomp($remainingQty, '0', self::SCALE) <= 0) {
            return [
                'remaining_qty' => '0.00',
                'inventory_amount' => '0.00',
                'cogs_amount' => $allocatedAmount,
                'unit_cost_delta' => '0.000000',
            ];
        }

        $inventoryAmount = bcdiv(bcmul($allocatedAmount, $remainingQty, self::RATE_SCALE), $originalQty, self::SCALE);
        $inventoryAmount = bccomp($inventoryAmount, $allocatedAmount, self::SCALE) > 0 ? $allocatedAmount : $inventoryAmount;

        return [
            'remaining_qty' => $remainingQty,
            'inventory_amount' => $inventoryAmount,
            'cogs_amount' => bcsub($allocatedAmount, $inventoryAmount, self::SCALE),
            'unit_cost_delta' => bcdiv($inventoryAmount, $remainingQty, self::RATE_SCALE),
        ];
    }

    /**
     * Guard periode hanya berlaku bila tanggal jatuh di tahun fiskal yang terdaftar (pola StockPostingService).
     */
    private function assertPeriodOpen(Carbon $date, ?int $companyId = null, ?int $branchId = null): void
    {
        $fiscalYearId = FiscalYear::query()
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->value('id');

        if ($fiscalYearId !== null) {
            $this->periodGuard->execute((int) $fiscalYearId, $date->toDateString(), $companyId, $branchId);
        }
    }
}
