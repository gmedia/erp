<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

/**
 * Produk demo WMS yang dilacak per lot dan per nomor seri (#1024).
 *
 * Dijalankan terakhir di DatabaseSeeder agar generator dokumen demo generik
 * (pembelian, penyesuaian, pergerakan stok) tidak memilih produk tracking ini
 * tanpa alokasi lot/serial.
 */
class WmsLotSerialSampleDataSeeder extends Seeder
{
    public function run(): void
    {
        $officeSuppliesCategory = ProductCategory::where('name', DemoMasterData::PRODUCT_CATEGORY_OFFICE_SUPPLIES)->first();
        $electronicsCategory = ProductCategory::where('name', DemoMasterData::PRODUCT_CATEGORY_ELECTRONICS)->first();
        $pieceUnit = Unit::where('symbol', 'pcs')->first();

        $lotProduct = Product::updateOrCreate(
            ['code' => 'PRD-LOT-0001'],
            [
                'name' => 'Cat Kayu Interior 5 Liter',
                'description' => 'Cat dasar air untuk interior, dilacak per lot produksi',
                'type' => 'finished_good',
                'product_category_id' => $officeSuppliesCategory->id,
                'unit_id' => $pieceUnit->id,
                'cost' => 185000,
                'selling_price' => 240000,
                'status' => 'active',
                'tracking_mode' => Product::TRACKING_LOT,
                'picking_strategy' => Product::PICKING_FEFO,
                'shelf_life_days' => 365,
            ]);

        $serialProduct = Product::updateOrCreate(
            ['code' => 'PRD-SRL-0001'],
            [
                'name' => 'Mesin Cetak Label Industri',
                'description' => 'Mesin cetak label dilacak per nomor seri dengan garansi pabrikan',
                'type' => 'finished_good',
                'product_category_id' => $electronicsCategory->id,
                'unit_id' => $pieceUnit->id,
                'cost' => 4200000,
                'selling_price' => 5600000,
                'status' => 'active',
                'tracking_mode' => Product::TRACKING_SERIAL,
                'picking_strategy' => Product::PICKING_FIFO,
            ]);

        $mainWarehouse = Warehouse::query()->orderBy('id')->first();

        if ($mainWarehouse !== null) {
            $companyId = $mainWarehouse->branch?->company_id;

            $this->seedLots($lotProduct, $mainWarehouse, $companyId);
            $this->seedSerials($serialProduct, $mainWarehouse, $companyId);
        }

        $this->command->info('WMS lot & serial sample data created successfully!');
    }

    /**
     * Lot realistis untuk seluruh stage: aktif yang kedaluwarsanya dekat (tab Segera Kedaluwarsa),
     * karantina, kedaluwarsa, dan habis terpakai. Idempoten lewat kunci (warehouse_id, product_id, lot_number).
     */
    private function seedLots(Product $product, Warehouse $warehouse, ?int $companyId): void
    {
        $lots = [
            [
                'lot_number' => 'LOT-2026-0001',
                'manufacture_date' => now()->subMonths(10)->toDateString(),
                'expiry_date' => now()->addDays(20)->toDateString(),
                'qty_on_hand' => 48,
                'qty_reserved' => 0,
                'unit_cost' => 185000,
                'status' => ProductLot::STATUS_ACTIVE,
                'notes' => 'Batch produksi bulan lalu, prioritas pengeluaran (FEFO)',
            ],
            [
                'lot_number' => 'LOT-2026-0002',
                'manufacture_date' => now()->subDays(15)->toDateString(),
                'expiry_date' => now()->addMonths(11)->toDateString(),
                'qty_on_hand' => 120,
                'qty_reserved' => 0,
                'unit_cost' => 187500,
                'status' => ProductLot::STATUS_QUARANTINE,
                'notes' => 'Menunggu hasil uji mutu sebelum dilepas ke stok tersedia',
            ],
            [
                'lot_number' => 'LOT-2025-0007',
                'manufacture_date' => now()->subMonths(15)->toDateString(),
                'expiry_date' => now()->subDays(25)->toDateString(),
                'qty_on_hand' => 18,
                'qty_reserved' => 0,
                'unit_cost' => 182000,
                'status' => ProductLot::STATUS_EXPIRED,
                'notes' => 'Melewati tanggal kedaluwarsa, ditahan untuk pemusnahan dan berita acara',
            ],
            [
                'lot_number' => 'LOT-2026-0003',
                'manufacture_date' => now()->subMonths(8)->toDateString(),
                'expiry_date' => now()->addMonths(4)->toDateString(),
                'qty_on_hand' => 0,
                'qty_reserved' => 0,
                'unit_cost' => 186000,
                'status' => ProductLot::STATUS_DEPLETED,
                'notes' => 'Seluruh stok lot sudah dikeluarkan ke pelanggan',
            ],
        ];

        foreach ($lots as $lot) {
            ProductLot::updateOrCreate(
                [
                    'warehouse_id' => $warehouse->id,
                    'product_id' => $product->id,
                    'lot_number' => $lot['lot_number'],
                ],
                [
                    'branch_id' => $warehouse->branch_id,
                    'company_id' => $companyId,
                    ...$lot,
                ]);
        }
    }

    /**
     * Nomor seri untuk seluruh stage: tersedia, dipesan, dikirim, dikembalikan, dan dihapusbukukan.
     * Idempoten lewat kunci (product_id, serial_number). Unit yang sudah dikirim tidak lagi
     * berada di gudang.
     */
    private function seedSerials(Product $product, Warehouse $warehouse, ?int $companyId): void
    {
        $serials = [
            ['LP-2026-000123', ProductSerial::STATUS_IN_STOCK, 2, 'Unit baru dari pemasok, garansi pabrikan', true],
            ['LP-2026-000124', ProductSerial::STATUS_RESERVED, 2, 'Dipesan untuk pesanan penjualan pelanggan, menunggu pengiriman', true],
            ['LP-2026-000125', ProductSerial::STATUS_DISPATCHED, 2, 'Sudah dikirim ke pelanggan melalui surat jalan', false],
            ['LP-2026-000126', ProductSerial::STATUS_RETURNED, 1, 'Dikembalikan pelanggan karena salah spesifikasi, menunggu pemeriksaan', true],
            ['LP-2026-000127', ProductSerial::STATUS_SCRAPPED, 0, 'Rusak berat saat pengiriman, dihapusbukukan dari persediaan', true],
        ];

        foreach ($serials as [$number, $status, $warrantyYears, $notes, $inWarehouse]) {
            ProductSerial::updateOrCreate(
                [
                    'product_id' => $product->id,
                    'serial_number' => $number,
                ],
                [
                    'company_id' => $companyId,
                    'branch_id' => $warehouse->branch_id,
                    'warehouse_id' => $inWarehouse ? $warehouse->id : null,
                    'product_lot_id' => null,
                    'status' => $status,
                    'warranty_end_date' => $warrantyYears > 0 ? now()->addYears($warrantyYears)->toDateString() : null,
                    'notes' => $notes,
                ]);
        }
    }
}
