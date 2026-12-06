<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use Illuminate\Database\Seeder;

/**
 * Titik pemesanan ulang awal untuk produk aktif di gudang yang sudah punya cabang.
 *
 * Idempoten: `updateOrCreate` berdasarkan pasangan (warehouse_id, product_id). Tidak
 * menanam `document_sequences` dan tidak menyimpan nilai organisasi tertentu.
 */
class WarehouseReorderPointSeeder extends Seeder
{
    private const MAX_PRODUCTS = 10;

    public function run(): void
    {
        $companyId = Company::query()->orderBy('id')->value('id');

        $warehouses = Warehouse::query()
            ->whereNotNull('branch_id')
            ->orderBy('id')
            ->limit(2)
            ->get(['id', 'branch_id']);

        if ($warehouses->isEmpty()) {
            return;
        }

        $products = Product::query()
            ->active()
            ->whereNotNull('unit_id')
            ->orderBy('id')
            ->limit(self::MAX_PRODUCTS)
            ->get(['id']);

        $profiles = [
            ['min_qty' => '10.0000', 'max_qty' => '60.0000', 'reorder_qty' => '30.0000', 'lead_time_days' => 5],
            ['min_qty' => '20.0000', 'max_qty' => '80.0000', 'reorder_qty' => '40.0000', 'lead_time_days' => 7],
            ['min_qty' => '5.0000', 'max_qty' => null, 'reorder_qty' => '20.0000', 'lead_time_days' => 3],
        ];

        foreach ($warehouses as $warehouse) {
            foreach ($products as $index => $product) {
                $profile = $profiles[$index % count($profiles)];

                WarehouseReorderPoint::query()->updateOrCreate(
                    [
                        'warehouse_id' => $warehouse->id,
                        'product_id' => $product->id,
                    ],
                    [
                        'company_id' => $companyId,
                        'branch_id' => $warehouse->branch_id,
                        'min_qty' => $profile['min_qty'],
                        'max_qty' => $profile['max_qty'],
                        'reorder_qty' => $profile['reorder_qty'],
                        'lead_time_days' => $profile['lead_time_days'],
                        'is_active' => true,
                        'notes' => 'Titik pemesanan ulang awal gudang.',
                    ],
                );
            }
        }
    }
}
