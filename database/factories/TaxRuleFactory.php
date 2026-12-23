<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Company;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * Nilai tarif di sini hanya data uji acak; kode produksi tidak boleh menanam tarif statutori.
 *
 * @extends Factory<TaxRule>
 */
class TaxRuleFactory extends Factory
{
    protected $model = TaxRule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Perusahaan default seperti BranchFactory; tes lintas perusahaan memberi `company_id` eksplisit.
            'company_id' => fn (): int => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
            'tax_group_id' => fn (array $attributes): TaxGroupFactory => TaxGroup::factory()->state(['company_id' => $attributes['company_id']]),
            'code' => 'TR-' . strtoupper(fake()->unique()->bothify('????##')),
            'name' => 'Aturan ' . fake()->unique()->word(),
            'tax_type' => fake()->randomElement(['ppn_output', 'ppn_input', 'pph_23', 'pph_4_2', 'pph_22', 'ppnbm']),
            'tax_object_code' => null,
            'rate_percent' => fake()->randomFloat(4, 0, 12),
            'dpp_basis_type' => 'full_price',
            'dpp_multiplier' => 1,
            'calculation_formula' => null,
            'is_inclusive' => false,
            'is_withholding' => false,
            'is_creditable' => true,
            'account_id' => Account::factory(),
            'effective_from' => Carbon::today()->subYear()->toDateString(),
            'effective_to' => null,
            'is_active' => true,
            'consultant_approved_at' => null,
            'consultant_approved_by_name' => null,
            'consultant_license_ref' => null,
            'u6_verification_notes' => null,
        ];
    }

    /**
     * Aturan pemotongan PPh (is_withholding = true). Tarif tetap acak (data uji).
     */
    public function withholding(): static
    {
        return $this->state(fn (): array => [
            'tax_type' => 'pph_23',
            'is_withholding' => true,
            'is_creditable' => false,
        ]);
    }

    /**
     * Aturan yang sudah lolos gerbang U6 (persetujuan konsultan).
     */
    public function consultantApproved(): static
    {
        return $this->state(fn (): array => [
            'consultant_approved_at' => now(),
            'consultant_approved_by_name' => fake()->name(),
            'consultant_license_ref' => 'LIC-' . fake()->unique()->numerify('######'),
        ]);
    }
}
