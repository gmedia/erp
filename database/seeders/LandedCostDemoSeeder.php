<?php

namespace Database\Seeders;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\LandedCost;
use App\Models\LandedCostLine;
use App\Support\Demo\DemoCalendar;
use Database\Seeders\Concerns\BuildsFxTreasuryDemoData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Biaya tambahan pengadaan (landed cost) untuk stage draf, diposting, dan dibatalkan (#1161).
 *
 * Setiap dokumen menempel pada penerimaan barang bulanan (`GR-YYYYMM-*`) terkonfirmasi yang berbeda.
 * Penerimaan bulanan dipilih karena PurchasingSampleDataSeeder membuat ulang item penerimaan miliknya
 * pada setiap seed, sedangkan item penerimaan bulanan stabil dan aman direferensikan alokasi. Alokasi hanya ada
 * pada dokumen yang pernah diposting (diposting dan dibatalkan); draf belum memiliki alokasi.
 * Nilai alokasi dibagi dengan BCMath dan sisa pembulatan jatuh ke baris terakhir sehingga
 * jumlah alokasi selalu sama dengan total biaya. Seeder hanya mencatat dokumen: tidak membuat
 * baris pergerakan stok maupun jurnal. Idempoten: kunci `landed_cost_number`.
 */
class LandedCostDemoSeeder extends Seeder
{
    use BuildsFxTreasuryDemoData;

    private const SCALE = 2;

    /**
     * Indeks penerimaan (urut terbaru) untuk tiap entri DOCUMENTS; draf (entri terakhir) = penerimaan terbaru.
     *
     * @var list<int>
     */
    private const RECEIPT_SLOTS = [1, 2, 3, 0];

    /**
     * @var list<array{status: string, method: string, currency: string, days: int, notes: string, lines: list<array{0: string, 1: string, 2: string}>}>
     */
    private const DOCUMENTS = [
        ['status' => LandedCost::STATUS_POSTED, 'method' => LandedCost::METHOD_VALUE, 'currency' => 'USD', 'days' => 6, 'notes' => 'Biaya impor pengiriman udara dan bea masuk atas penerimaan barang', 'lines' => [[LandedCostLine::COST_TYPE_FREIGHT, 'Biaya angkut udara dari pemasok luar negeri', '640.00'], [LandedCostLine::COST_TYPE_INSURANCE, 'Asuransi pengiriman barang impor', '85.00']]],
        ['status' => LandedCost::STATUS_POSTED, 'method' => LandedCost::METHOD_QUANTITY, 'currency' => 'IDR', 'days' => 3, 'notes' => 'Biaya bongkar muat dan pengiriman dari pelabuhan ke gudang utama', 'lines' => [[LandedCostLine::COST_TYPE_HANDLING, 'Jasa bongkar muat di gudang utama', '1350000.00'], [LandedCostLine::COST_TYPE_FREIGHT, 'Ongkos angkut truk dari pelabuhan', '2400000.00']]],
        ['status' => LandedCost::STATUS_CANCELLED, 'method' => LandedCost::METHOD_EQUAL, 'currency' => 'IDR', 'days' => 4, 'notes' => 'Biaya kepabeanan yang dibatalkan karena tagihan ganda dari agen', 'lines' => [[LandedCostLine::COST_TYPE_CUSTOMS, 'Biaya pengurusan dokumen kepabeanan', '1800000.00']]],
        ['status' => LandedCost::STATUS_DRAFT, 'method' => LandedCost::METHOD_VALUE, 'currency' => 'IDR', 'days' => 2, 'notes' => 'Draf biaya pengiriman tambahan menunggu tagihan final dari ekspedisi', 'lines' => [[LandedCostLine::COST_TYPE_FREIGHT, 'Biaya ekspedisi pengiriman tambahan', '950000.00'], [LandedCostLine::COST_TYPE_OTHER, 'Biaya penanganan khusus barang rapuh', '275000.00']]],
    ];

    public function run(): void
    {
        $this->resetDocumentCounters();
        $receipts = GoodsReceipt::query()
            ->with(['items', 'purchaseOrder', 'warehouse.branch'])
            ->where('status', 'confirmed')
            ->where('gr_number', 'regexp', '^GR-[0-9]{6}-')
            ->whereHas('items', fn ($query) => $query->where('quantity_accepted', '>', 0))
            ->whereDate('receipt_date', '>=', DemoCalendar::windowStart())
            ->orderByDesc('receipt_date')
            ->orderBy('id')
            ->limit(count(self::DOCUMENTS))
            ->get();

        // Draf (satu-satunya dokumen actionable) menempel pada penerimaan terbaru di tahun fiskal
        // terbuka saat ini; dokumen riwayat memakai penerimaan yang lebih lama.
        foreach (self::DOCUMENTS as $index => $definition) {
            $receipt = $receipts[self::RECEIPT_SLOTS[$index]] ?? null;

            if ($receipt !== null) {
                $this->seedDocument($definition, $receipt);
            }
        }
    }

    /**
     * @param  array{status: string, method: string, currency: string, days: int, notes: string, lines: list<array{0: string, 1: string, 2: string}>}  $definition
     */
    private function seedDocument(array $definition, GoodsReceipt $receipt): void
    {
        $date = $this->costDate($receipt, $definition['days']);
        $rate = $this->rateFor($definition['currency'], $date);
        $total = $this->sumLines($definition['lines']);
        $baseTotal = bcmul($total, $rate, self::SCALE);
        $userId = $this->demoAdminUserId();
        $status = $definition['status'];

        $landedCost = LandedCost::query()->updateOrCreate(
            ['landed_cost_number' => $this->nextDemoNumber('LC', $date)],
            [
                'company_id' => $receipt->warehouse->branch->company_id ?? $this->demoCompanyId(),
                'branch_id' => $receipt->warehouse->branch_id,
                'goods_receipt_id' => $receipt->id,
                'cost_date' => $date->toDateString(),
                'allocation_method' => $definition['method'],
                'currency' => $definition['currency'],
                'exchange_rate' => $rate,
                'total_cost' => $total,
                'base_total_cost' => $baseTotal,
                'status' => $status,
                'notes' => $definition['notes'],
                'created_by' => $userId,
                ...$this->lifecycle($status, $date, $userId),
            ],
        );

        $this->replaceLines($landedCost, $definition['lines'], $rate, $receipt);
        $this->replaceAllocations($landedCost, $receipt, $baseTotal, $status);
        $this->stampAt($landedCost, $date);
    }

    private function costDate(GoodsReceipt $receipt, int $days): Carbon
    {
        $date = Carbon::parse($receipt->receipt_date)->addDays($days)->startOfDay();
        $today = now()->startOfDay();

        return $date->greaterThan($today) ? $today : $date;
    }

    private function rateFor(string $currency, Carbon $date): string
    {
        if ($currency === 'IDR') {
            return '1.000000';
        }

        $index = DemoCalendar::indexOf($date) ?? 0;

        return ExchangeRateDemoSeeder::COMMERCIAL_RATES[$currency][$index];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $lines
     */
    private function sumLines(array $lines): string
    {
        $total = '0.00';

        foreach ($lines as [, , $amount]) {
            $total = bcadd($total, $amount, self::SCALE);
        }

        return $total;
    }

    /**
     * @return array<string, mixed>
     */
    private function lifecycle(string $status, Carbon $date, ?int $userId): array
    {
        $wasPosted = $status !== LandedCost::STATUS_DRAFT;
        $isCancelled = $status === LandedCost::STATUS_CANCELLED;

        return [
            'posted_by' => $wasPosted ? $userId : null,
            'posted_at' => $wasPosted ? $date->copy()->setTime(14, 0) : null,
            'cancelled_by' => $isCancelled ? $userId : null,
            'cancelled_at' => $isCancelled ? $date->copy()->addDay()->setTime(9, 30) : null,
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $lines
     */
    private function replaceLines(LandedCost $landedCost, array $lines, string $rate, GoodsReceipt $receipt): void
    {
        $landedCost->lines()->delete();
        $creditAccountId = $this->demoAccountId('21100', $landedCost->cost_date?->toDateString());

        foreach ($lines as [$type, $description, $amount]) {
            $landedCost->lines()->create([
                'cost_type' => $type,
                'description' => $description,
                'supplier_id' => $receipt->purchaseOrder->supplier_id,
                'credit_account_id' => $creditAccountId,
                'amount' => $amount,
                'base_amount' => bcmul($amount, $rate, self::SCALE),
            ]);
        }
    }

    private function replaceAllocations(LandedCost $landedCost, GoodsReceipt $receipt, string $baseTotal, string $status): void
    {
        $landedCost->allocations()->delete();

        if ($status === LandedCost::STATUS_DRAFT) {
            return;
        }

        $items = $receipt->items->values();
        $weights = $items->map(fn (GoodsReceiptItem $item) => $this->weight($landedCost->allocation_method, $item))->all();
        $shares = $this->split($baseTotal, $weights);

        foreach ($items as $index => $item) {
            $this->createAllocation($landedCost, $item, $shares[$index], $receipt->warehouse_id);
        }
    }

    private function weight(string $method, GoodsReceiptItem $item): string
    {
        return match ($method) {
            LandedCost::METHOD_QUANTITY => (string) $item->quantity_accepted,
            LandedCost::METHOD_EQUAL => '1',
            default => bcmul((string) $item->quantity_accepted, (string) $item->unit_price, self::SCALE),
        };
    }

    private function createAllocation(LandedCost $landedCost, GoodsReceiptItem $item, string $share, int $warehouseId): void
    {
        $quantity = (string) $item->quantity_accepted;
        $perUnit = bccomp($quantity, '0', self::SCALE) > 0 ? bcdiv($share, $quantity, 6) : '0.000000';

        $landedCost->allocations()->create([
            'goods_receipt_item_id' => $item->id,
            'product_id' => $item->product_id,
            'warehouse_id' => $warehouseId,
            'original_qty' => $quantity,
            'remaining_qty_at_post' => $quantity,
            'allocated_amount' => $share,
            'inventory_amount' => $share,
            'cogs_amount' => '0.00',
            'unit_cost_delta' => $perUnit,
        ]);
    }

    /**
     * Bagi total menurut bobot; sisa pembulatan jatuh ke elemen terakhir.
     *
     * @param  list<string>  $weights
     * @return list<string>
     */
    private function split(string $total, array $weights): array
    {
        $weightSum = '0';

        foreach ($weights as $weight) {
            $weightSum = bcadd($weightSum, $weight, self::SCALE);
        }

        if (bccomp($weightSum, '0', self::SCALE) <= 0) {
            // Tanpa bobot positif, seluruh biaya jatuh ke baris terakhir (tidak pernah membagi dengan nol).
            $shares = array_fill(0, count($weights), '0.00');
            $shares[count($weights) - 1] = $total;

            return $shares;
        }

        $shares = [];
        $assigned = '0.00';
        $last = count($weights) - 1;

        foreach ($weights as $index => $weight) {
            $share = $index === $last
                ? bcsub($total, $assigned, self::SCALE)
                : bcdiv(bcmul($total, $weight, 6), $weightSum, self::SCALE);
            $assigned = bcadd($assigned, $share, self::SCALE);
            $shares[] = $share;
        }

        return $shares;
    }
}
