<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * Batch ekspor Coretax berstatus antre. Nomor batch berformat `CTX-YYYYMM-NNNN`.
 *
 * @extends Factory<CoretaxExportBatch>
 */
class CoretaxExportBatchFactory extends Factory
{
    protected $model = CoretaxExportBatch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $period = Carbon::today()->subMonth();

        return [
            'branch_id' => fn () => Branch::factory(),
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'batch_number' => fn (array $attributes): string => sprintf(
                'CTX-%04d%02d-%s',
                (int) $attributes['tax_period_year'],
                (int) $attributes['tax_period_month'],
                strtoupper(fake()->unique()->bothify('####')),
            ),
            'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
            'coretax_export_template_id' => fn (array $attributes): int => CoretaxExportTemplate::factory()
                ->forType((string) $attributes['export_type'])
                ->create()
                ->getKey(),
            'schema_version' => '2026.1',
            'tax_period_month' => (int) $period->month,
            'tax_period_year' => (int) $period->year,
            'is_simulation' => false,
            'record_count' => 0,
            'total_dpp_idr' => '0.00',
            'total_tax_idr' => '0.00',
            'status' => CoretaxExportBatch::STATUS_QUEUED,
            'storage_disk' => 'public',
            'storage_path' => null,
            'checksum_sha256' => null,
            'consultant_signoff_ref' => null,
            'error_message' => null,
            'requested_by' => null,
            'completed_at' => null,
        ];
    }

    public function simulation(): static
    {
        return $this->state(fn (): array => ['is_simulation' => true]);
    }

    public function completed(): static
    {
        return $this->state(fn (): array => [
            'status' => CoretaxExportBatch::STATUS_COMPLETED,
            'completed_at' => Carbon::now(),
        ]);
    }
}
