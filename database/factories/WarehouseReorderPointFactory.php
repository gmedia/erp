<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WarehouseReorderPoint>
 */
class WarehouseReorderPointFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = WarehouseReorderPoint::class;

    /**
     * Define the model's default state.
     *
     * `ulid` sengaja tidak diisi: trait HasPublicUlid mengisinya otomatis (lowercase kanonik).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $minQty = $this->faker->randomFloat(4, 5, 25);

        return [
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'warehouse_id' => Warehouse::factory(),
            'branch_id' => fn (array $attributes): int => $this->resolveBranchId($attributes),
            'product_id' => Product::factory(),
            'min_qty' => $minQty,
            'max_qty' => $this->faker->randomFloat(4, 40, 100),
            'reorder_qty' => $this->faker->randomFloat(4, 20, 50),
            'preferred_supplier_id' => null,
            'lead_time_days' => $this->faker->numberBetween(3, 14),
            'is_active' => true,
            'notes' => null,
            'created_by' => null,
            'updated_by' => null,
        ];
    }

    public function forSupplier(Supplier $supplier): static
    {
        return $this->state(fn (): array => ['preferred_supplier_id' => $supplier->id]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    /**
     * Cabang mengikuti gudang. Bila gudang belum punya cabang, dibuat cabang baru
     * agar FK `branch_id` tetap valid dan konsisten dengan `warehouse->branch_id`.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function resolveBranchId(array $attributes): int
    {
        $warehouse = Warehouse::query()->find($attributes['warehouse_id']);
        $branchId = $warehouse?->branch_id;

        if ($branchId !== null) {
            return (int) $branchId;
        }

        $branch = Branch::factory()->create();

        if ($warehouse !== null) {
            $warehouse->forceFill(['branch_id' => $branch->id])->save();
        }

        return (int) $branch->id;
    }
}
