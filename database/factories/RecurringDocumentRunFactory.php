<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\RecurringDocument;
use App\Models\RecurringDocumentRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringDocumentRun>
 */
class RecurringDocumentRunFactory extends Factory
{
    protected $model = RecurringDocumentRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $scheduled = now()->toDateString();

        return [
            'recurring_document_id' => RecurringDocument::factory(),
            'company_id' => Company::factory(),
            'scheduled_date' => $scheduled,
            'status' => RecurringDocumentRun::STATUS_GENERATED,
            'customer_invoice_id' => null,
            'supplier_bill_id' => null,
            'idempotency_key' => 'rdr-' . fake()->unique()->bothify('####-????'),
            'error_message' => null,
            'executed_by' => null,
            'executed_at' => now(),
        ];
    }
}
