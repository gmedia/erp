<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\Concerns\ReopensDemoPeriodClosings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

class StockAdjustmentSampleDataSeeder extends Seeder
{
    use ReopensDemoPeriodClosings;

    protected function seedDemoData(): void
    {
        $adminUserId = User::query()
            ->where('email', config('app.admin'))
            ->value('id') ?? User::query()->value('id');

        $warehouse = Warehouse::query()->where('code', DemoMasterData::WAREHOUSE_MAIN_CODE)->first();

        if ($warehouse === null) {
            $branchId = Branch::query()
                ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
                ->value('id') ?? Branch::query()->value('id');
            $warehouse = Warehouse::updateOrCreate(
                ['branch_id' => $branchId, 'code' => DemoMasterData::WAREHOUSE_MAIN_CODE],
                ['name' => DemoMasterData::WAREHOUSE_MAIN_NAME]
            );
        }

        $branchIdForStock = $warehouse->branch_id ?? Branch::query()->value('id');
        $products = $this->ensureProductsWithStock();

        $year = now()->format('Y');

        // Format nomor berubah (SA-…-9100xx → SA-…-000001..): ganti nama HANYA
        // nomor demo lama, dengan update in-place agar journal & movement yang
        // menempel tidak menjadi yatim. Nomor pengguna tidak tersentuh.
        foreach (range(0, 4) as $index) {
            $legacy = sprintf('SA-%s-9100%02d', $year, $index);
            $target = sprintf('SA-%s-%06d', $year, $index + 1);

            if (StockAdjustment::query()->where('adjustment_number', $legacy)->exists()
                && ! StockAdjustment::query()->where('adjustment_number', $target)->exists()) {
                StockAdjustment::query()->where('adjustment_number', $legacy)->update(['adjustment_number' => $target]);
            }
        }

        $samples = [
            // Saldo awal stok (approved) agar rantai `balance_after` dimulai
            // dari nilai positif sebelum dokumen lain (W7-04).
            [
                'adjustment_number' => "SA-{$year}-000001",
                'status' => 'approved',
                'adjustment_date' => "{$year}-01-02",
                'adjustment_type' => 'initial_stock',
                'inventory_stocktake_id' => null,
                'approved' => ['approved_by' => $adminUserId, 'approved_at' => Carbon::parse("{$year}-01-02 09:00")],
                'items' => $this->makeOpeningStockItems(),
            ],
            [
                'adjustment_number' => "SA-{$year}-000002",
                'status' => 'draft',
                'adjustment_date' => now()->subDays(6)->toDateString(),
                'adjustment_type' => 'other',
                'inventory_stocktake_id' => null,
                'approved' => null,
                'items' => $this->makeManualAdjustmentItems($products, $branchIdForStock, -2.0),
            ],
            [
                'adjustment_number' => "SA-{$year}-000003",
                'status' => 'pending_approval',
                'adjustment_date' => now()->subDays(5)->toDateString(),
                'adjustment_type' => 'damage',
                'inventory_stocktake_id' => null,
                'approved' => null,
                'items' => $this->makeManualAdjustmentItems($products, $branchIdForStock, -5.0),
            ],
            [
                'adjustment_number' => "SA-{$year}-000004",
                'status' => 'approved',
                'adjustment_date' => now()->subDays(3)->toDateString(),
                'adjustment_type' => 'correction',
                'inventory_stocktake_id' => null,
                'approved' => ['approved_by' => $adminUserId, 'approved_at' => now()->subDays(2)],
                'items' => $this->makeManualAdjustmentItems($products, $branchIdForStock, 3.0),
            ],
            [
                'adjustment_number' => "SA-{$year}-000005",
                'status' => 'cancelled',
                'adjustment_date' => now()->subDays(2)->toDateString(),
                'adjustment_type' => 'expired',
                'inventory_stocktake_id' => null,
                'approved' => null,
                'items' => $this->makeManualAdjustmentItems($products, $branchIdForStock, -1.0),
            ],
        ];

        foreach ($samples as $sample) {
            $items = $sample['items'];
            unset($sample['items']);

            $approved = $sample['approved'];
            unset($sample['approved']);

            $adjustment = StockAdjustment::updateOrCreate(
                ['adjustment_number' => $sample['adjustment_number']],
                array_merge([
                    'warehouse_id' => $warehouse->id,
                    'notes' => 'Penyesuaian stok hasil stocktake',
                    'created_by' => $adminUserId,
                ], $approved ?? [], [
                    'adjustment_date' => $sample['adjustment_date'],
                    'adjustment_type' => $sample['adjustment_type'],
                    'status' => $sample['status'],
                    'inventory_stocktake_id' => $sample['inventory_stocktake_id'],
                ])
            );

            foreach ($items as $item) {
                StockAdjustmentItem::updateOrCreate(
                    [
                        'stock_adjustment_id' => $adjustment->id,
                        'product_id' => $item['product_id'],
                    ],
                    [
                        'unit_id' => $item['unit_id'],
                        'quantity_before' => $item['quantity_before'],
                        'quantity_adjusted' => $item['quantity_adjusted'],
                        'quantity_after' => $item['quantity_after'],
                        'unit_cost' => $item['unit_cost'],
                        'total_cost' => $item['total_cost'],
                        'reason' => $item['reason'],
                    ]
                );
            }

            $productIds = array_map(fn ($item) => (int) $item['product_id'], $items);
            $adjustment->items()
                ->whereNotIn('product_id', $productIds)
                ->delete();
        }
    }

    /**
     * Barang penyesuaian = produk katalog yang sudah ada (#503 butir 1). Duplikat `INV-2026-*`
     * dialihkan dan dihapus oleh seeder opname yang berjalan lebih dulu.
     */
    private function ensureProductsWithStock(): Collection
    {
        $products = DemoMasterData::stockDemoProducts();

        if ($products->count() < count(DemoMasterData::STOCK_DEMO_PRODUCT_CODES)) {
            throw new RuntimeException('Katalog demo belum lengkap; jalankan ProductSampleDataSeeder dulu.');
        }

        return $products;
    }

    /**
     * Saldo awal per produk (semua produk aktif) pada gudang utama.
     *
     * @return array<int, array<string, mixed>>
     */
    private function makeOpeningStockItems(): array
    {
        $items = [];
        $baseQuantity = 50.0;

        // Produk jasa (type=service) tidak disimpan di gudang, jadi tidak punya saldo awal.
        // Produk demo manufaktur dikecualikan agar db:seed berulang tidak menambah saldo awal/stock_movements (idempoten).
        $products = Product::query()
            ->where('type', '!=', 'service')
            ->where('tracking_mode', Product::TRACKING_NONE)
            ->whereNotIn('code', ManufacturingDemoSeeder::PRODUCT_CODES)
            ->orderBy('id')
            ->get();

        foreach ($products as $product) {
            $unitCost = (float) $product->cost;

            $items[] = [
                'product_id' => (int) $product->id,
                'unit_id' => (int) $product->unit_id,
                'quantity_before' => 0.0,
                'quantity_adjusted' => $baseQuantity,
                'quantity_after' => $baseQuantity,
                'unit_cost' => $unitCost,
                'total_cost' => $baseQuantity * $unitCost,
                'reason' => 'Saldo awal stok saat migrasi data',
            ];
        }

        return $items;
    }

    private function makeManualAdjustmentItems(Collection $products, int $branchId, float $adjustment): array
    {
        $items = [];
        $i = 0;

        foreach ($products as $product) {
            $i++;
            if ($i > 2) {
                break;
            }

            $quantityBefore = 100.0;

            $quantityAdjusted = $adjustment;
            $quantityAfter = $quantityBefore + $quantityAdjusted;
            $unitCost = (float) $product->cost;
            $totalCost = abs($quantityAdjusted) * $unitCost;

            $items[] = [
                'product_id' => (int) $product->id,
                'unit_id' => (int) $product->unit_id,
                'quantity_before' => $quantityBefore,
                'quantity_adjusted' => $quantityAdjusted,
                'quantity_after' => $quantityAfter,
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
                'reason' => 'Penyesuaian stok hasil opname fisik',
            ];
        }

        return $items;
    }
}
