<?php

namespace Database\Factories;

use App\Models\Asset;
use App\Models\AssetMaintenanceSchedule;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssetMaintenanceSchedule>
 */
class AssetMaintenanceScheduleFactory extends Factory
{
    protected $model = AssetMaintenanceSchedule::class;

    public function definition(): array
    {
        $frequency = $this->faker->randomElement(AssetMaintenanceSchedule::FREQUENCIES);

        return [
            'company_id' => fn (array $attributes): int => (int) (Asset::query()->whereKey($attributes['asset_id'])->value('company_id') ?? Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')),
            'branch_id' => fn (array $attributes): ?int => Asset::query()->whereKey($attributes['asset_id'])->value('branch_id'),
            'asset_id' => Asset::factory(),
            'title' => $this->faker->randomElement([
                'Compressor Oil Service',
                'Server Room Cooling Inspection',
                'Generator Load Test',
                'Forklift Hydraulic Check',
                'Analytical Balance Calibration',
            ]),
            'maintenance_type' => $this->faker->randomElement(AssetMaintenanceSchedule::MAINTENANCE_TYPES),
            'frequency' => $frequency,
            'interval_days' => $frequency === AssetMaintenanceSchedule::FREQUENCY_CUSTOM_DAYS ? $this->faker->numberBetween(7, 90) : null,
            'next_due_date' => now()->addDays(7)->toDateString(),
            'last_generated_for_date' => null,
            'estimated_cost' => $this->faker->optional(0.7)->randomFloat(2, 100000, 5000000),
            'assigned_to_employee_id' => null,
            'notes' => $this->faker->optional(0.5)->sentence(),
            'is_active' => true,
            'created_by_user_id' => null,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    public function customDays(int $days): static
    {
        return $this->state(fn (): array => [
            'frequency' => AssetMaintenanceSchedule::FREQUENCY_CUSTOM_DAYS,
            'interval_days' => $days,
        ]);
    }
}
