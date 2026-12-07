<?php

namespace Database\Factories;

use App\Models\BomHeader;
use App\Models\BomVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BomVersion>
 */
class BomVersionFactory extends Factory
{
    protected $model = BomVersion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bom_header_id' => BomHeader::factory(),
            'version_number' => 1,
            'status' => BomVersion::STATUS_DRAFT,
            'standard_batch_size' => '1.0000',
            'standard_overhead_cost' => '0.00',
            'notes' => null,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['status' => BomVersion::STATUS_ACTIVE]);
    }
}
