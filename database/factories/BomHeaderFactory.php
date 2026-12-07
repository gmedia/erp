<?php

namespace Database\Factories;

use App\Models\BomHeader;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BomHeader>
 */
class BomHeaderFactory extends Factory
{
    protected $model = BomHeader::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => null,
            'branch_id' => null,
            'finished_product_id' => Product::factory()->finishedGood(),
            'code' => 'BOM-' . strtoupper(fake()->unique()->bothify('??####')),
            'name' => 'BOM ' . fake()->words(2, true),
            'description' => null,
            'is_active' => true,
        ];
    }
}
