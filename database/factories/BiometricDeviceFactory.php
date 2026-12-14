<?php

namespace Database\Factories;

use App\Models\BiometricDevice;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BiometricDevice>
 */
class BiometricDeviceFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = BiometricDevice::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'name' => 'Mesin Absensi ' . $this->faker->unique()->numerify('##'),
            'serial_number' => strtoupper($this->faker->unique()->bothify('ZK########')),
            'token_hash' => hash('sha256', $this->faker->unique()->uuid()),
            'last_seen_at' => null,
            'is_active' => true,
        ];
    }
}
