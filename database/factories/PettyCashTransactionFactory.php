<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PettyCashTransaction>
 */
class PettyCashTransactionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'transaction_number' => 'PCV-' . now()->format('Y') . '-' . strtoupper(Str::random(8)),
            'petty_cash_fund_id' => PettyCashFund::factory(),
            'branch_id' => fn (array $attributes): ?int => PettyCashFund::query()->whereKey($attributes['petty_cash_fund_id'])->value('branch_id'),
            'company_id' => fn (array $attributes): ?int => Branch::query()->whereKey($attributes['branch_id'])->value('company_id'),
            'type' => PettyCashTransaction::TYPE_OPENING,
            'transaction_date' => $this->faker->dateTimeBetween('-30 days', 'now')->format('Y-m-d'),
            'expense_category_id' => null,
            'department_id' => null,
            'counterpart_account_id' => null,
            'amount' => '250000.00',
            'description' => 'Pengisian kas kecil operasional',
            'receipt_path' => null,
            'status' => PettyCashTransaction::STATUS_DRAFT,
            'journal_entry_id' => null,
            'reversal_journal_entry_id' => null,
            'created_by' => null,
            'approved_by' => null,
            'posted_at' => null,
        ];
    }
}
