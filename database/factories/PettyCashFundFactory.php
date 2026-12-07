<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Branch;
use App\Models\PettyCashFund;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PettyCashFund>
 */
class PettyCashFundFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'KK-' . strtoupper(Str::random(6)),
            'name' => 'Kas Kecil ' . $this->faker->randomElement(['Operasional', 'Gudang', 'Admin']),
            'branch_id' => Branch::factory(),
            'company_id' => fn (array $attributes): ?int => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
            'gl_account_id' => fn (): ?int => Account::query()
                ->whereHas('coaVersion', fn ($query) => $query->where('name', 'COA 2026 Enhanced'))
                ->where('code', '11120')
                ->value('id'),
            'custodian_employee_id' => null,
            'currency' => 'IDR',
            'imprest_limit' => '5000000.00',
            'current_balance' => '0.00',
            'is_active' => true,
        ];
    }
}
