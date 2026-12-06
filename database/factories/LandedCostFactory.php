<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\LandedCost;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LandedCost>
 */
class LandedCostFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = LandedCost::class;

    /**
     * Define the model's default state.
     *
     * `ulid` sengaja tidak diisi: trait HasPublicUlid mengisinya otomatis. Nomor dokumen dibuat unik
     * per baris; pembuatan lewat API tetap memakai GenerateDefaultDocumentNumberAction.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'landed_cost_number' => 'LCF-' . $this->faker->unique()->numerify('########'),
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'branch_id' => fn (): int => Branch::factory()->create()->id,
            'goods_receipt_id' => GoodsReceipt::factory(),
            'cost_date' => $this->faker->dateTimeBetween('-30 days', 'now')->format('Y-m-d'),
            'allocation_method' => LandedCost::METHOD_VALUE,
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'total_cost' => '0.00',
            'base_total_cost' => '0.00',
            'status' => LandedCost::STATUS_DRAFT,
            'notes' => null,
            'posted_by' => null,
            'posted_at' => null,
            'cancelled_by' => null,
            'cancelled_at' => null,
            'created_by' => null,
        ];
    }

    public function posted(): static
    {
        return $this->state(fn (): array => [
            'status' => LandedCost::STATUS_POSTED,
            'posted_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (): array => [
            'status' => LandedCost::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);
    }
}
