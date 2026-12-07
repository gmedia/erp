<?php

namespace Database\Factories;

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Product;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BillOfMaterial>
 */
class BillOfMaterialFactory extends Factory
{
    protected $model = BillOfMaterial::class;

    /**
     * Versi 1 (draft) untuk produk jadi; header dibuat otomatis bila belum ada.
     */
    public static function versionFor(int $finishedProductId): BomVersion
    {
        $header = BomHeader::query()->firstOrCreate(
            ['finished_product_id' => $finishedProductId],
            BomHeader::factory()->make(['finished_product_id' => $finishedProductId])->getAttributes(),
        );

        return BomVersion::query()->firstOrCreate(
            ['bom_header_id' => $header->id, 'version_number' => 1],
            ['status' => BomVersion::STATUS_ACTIVE, 'standard_batch_size' => '1.0000', 'standard_overhead_cost' => '0.00'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Versi mengikuti produk jadi baris ini: header dibuat bila belum ada, versi 1 dipakai ulang.
            'bom_version_id' => fn (array $attributes): int => self::versionFor((int) $attributes['finished_product_id'])->id,
            'company_id' => fn (array $attributes): ?int => BomVersion::query()
                ->whereKey($attributes['bom_version_id'])
                ->first()?->header?->company_id,
            'finished_product_id' => Product::factory()->finishedGood()->manufactured(),
            'raw_material_id' => Product::factory()->rawMaterial(),
            'quantity' => fake()->randomFloat(4, 0.1, 100),
            'waste_percentage' => fake()->randomFloat(2, 0, 10),
            'unit_id' => Unit::factory(),
            'notes' => fake()->optional()->sentence(),
        ];
    }
}
