<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    protected $model = Project::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $year = Carbon::now()->format('Y');

        return [
            'company_id' => fn (array $attributes): ?int => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
            'branch_id' => Branch::factory(),
            'project_number' => 'PRJ-' . $year . '-' . $this->faker->unique()->numerify('9####'),
            'name' => $this->faker->randomElement(['Implementasi Sistem Gudang', 'Instalasi Jaringan Kantor', 'Renovasi Showroom']),
            'description' => null,
            'billing_type' => 'fixed_price',
            'status' => Project::STATUS_DRAFT,
            'contract_value' => '150000000.00',
            'budget_amount' => '100000000.00',
            'start_date' => Carbon::now()->startOfMonth()->toDateString(),
            'target_end_date' => Carbon::now()->addMonths(3)->toDateString(),
        ];
    }
}
