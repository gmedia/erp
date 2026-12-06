<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\ProductCategory;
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
            ProductSerial::updateOrCreate(
                [
                    'product_id' => $serialProduct->id,
                    'serial_number' => 'LP-2026-000123',
                ],
                [
                    'branch_id' => $mainWarehouse->branch_id,
                    'warehouse_id' => $mainWarehouse->id,
                    'product_lot_id' => null,
                    'status' => ProductSerial::STATUS_IN_STOCK,
                    'warranty_end_date' => now()->addYears(2)->toDateString(),
                    'notes' => 'Unit baru dari pemasok, garansi pabrikan',
                ]);
        }

        $this->command->info('WMS lot & serial sample data created successfully!');
    }
}
