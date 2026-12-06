<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmOpportunity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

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
            'opportunity_number' => 'OPP-' . date('Y') . '-' . fake()->unique()->numerify('######'),
            'branch_id' => Branch::factory(),
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'crm_lead_id' => null,
            'customer_id' => null,
            'owner_id' => User::factory(),
            'title' => fake()->randomElement(self::PROJECTS),
            'stage' => $stage,
            'probability' => $stage === CrmOpportunity::STAGE_PROPOSAL ? 60 : 20,
            'expected_amount' => fake()->numberBetween(5, 500) * 1000000,
            'currency' => 'IDR',
            'expected_close_date' => Carbon::today()->addDays(fake()->numberBetween(14, 90))->toDateString(),
            'closed_at' => null,
            'lost_reason' => null,
            'status' => CrmOpportunity::STATUS_OPEN,
            'sales_quotation_id' => null,
            'notes' => null,
            'created_by' => null,
        ];
    }
}
