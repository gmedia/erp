<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\RecurringDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringDocument>
 */
class RecurringDocumentFactory extends Factory
{
    protected $model = RecurringDocument::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = now()->startOfDay();

        return [
            'company_id' => fn (): int => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
            'branch_id' => fn (array $attributes): BranchFactory => Branch::factory()->state([
                'company_id' => $attributes['company_id'],
            ]),
            'document_type' => RecurringDocument::TYPE_CUSTOMER_INVOICE,
            'code' => 'RCD-' . strtoupper(fake()->unique()->bothify('####-????')),
            'name' => 'Penagihan Berkala ' . fake()->unique()->word(),
            'customer_id' => null,
            'supplier_id' => null,
            'currency' => 'IDR',
            'exchange_rate' => null,
            'payment_term_days' => 30,
            'frequency' => RecurringDocument::FREQUENCY_MONTHLY,
            'interval_count' => 1,
            'start_date' => $start->toDateString(),
            'end_date' => null,
            'next_run_date' => $start->toDateString(),
            'last_run_at' => null,
            'max_occurrences' => null,
            'run_count' => 0,
            'generation_mode' => RecurringDocument::MODE_DRAFT,
            'status' => RecurringDocument::STATUS_ACTIVE,
            'notes' => null,
            'created_by' => null,
            'updated_by' => null,
        ];
    }
}
