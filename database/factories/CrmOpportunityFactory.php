<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\CrmOpportunity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<CrmOpportunity>
 */
class CrmOpportunityFactory extends Factory
{
    /**
     * @var list<string>
     */
    private const PROJECTS = [
        'Pengadaan Kemasan Kardus Tahunan',
        'Kontrak Suplai Bahan Baku Pangan',
        'Armada Distribusi Wilayah Timur',
        'Renovasi Gudang Penyimpanan',
        'Lisensi Perangkat Lunak Gudang',
    ];

    protected $model = CrmOpportunity::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $stage = fake()->randomElement([CrmOpportunity::STAGE_QUALIFICATION, CrmOpportunity::STAGE_PROPOSAL]);

        return [
            'ulid' => (string) Str::ulid(),
            'opportunity_name' => fake()->randomElement(self::PROJECTS),
            'crm_lead_id' => null,
            'customer_id' => null,
            'branch_id' => Branch::factory(),
            'owner_id' => User::factory(),
            'stage' => $stage,
            'status' => CrmOpportunity::STATUS_OPEN,
            'expected_value' => fake()->numberBetween(5, 500) * 1000000,
            'probability_percent' => $stage === CrmOpportunity::STAGE_PROPOSAL ? 60 : 20,
            'expected_close_date' => Carbon::today()->addDays(fake()->numberBetween(14, 90))->toDateString(),
            'closed_at' => null,
            'lost_reason' => null,
            'notes' => null,
        ];
    }
}
