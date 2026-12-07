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
            'yield_quantity' => '1.0000',
            'notes' => null,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['status' => BomVersion::STATUS_ACTIVE]);
    }
}
