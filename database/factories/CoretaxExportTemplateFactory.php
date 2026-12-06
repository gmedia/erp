<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\CoretaxExportTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * Template ekspor Coretax berversi. `mapping_config` hanya contoh struktur yang dapat diubah
 * konsultan lewat data; kode produksi tidak menanam skema XML/CSV.
 *
 * Default belum disetujui U6 (`consultant_approved_at = null`).
 *
 * @extends Factory<CoretaxExportTemplate>
 */
class CoretaxExportTemplateFactory extends Factory
{
    protected $model = CoretaxExportTemplate::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $exportType = CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML;

        return [
            'company_id' => fn () => Company::query()->value('id') ?? Company::factory(),
            'code' => 'CTX-' . strtoupper(fake()->unique()->bothify('??##')) . '-' . Carbon::today()->format('Ym'),
            'name' => 'Templat Ekspor Coretax',
            'export_type' => $exportType,
            'schema_version' => '2026.1',
            'xml_namespace' => 'urn:djp:coretax:faktur:2026',
            'mapping_config' => [
                'root_element' => 'FakturPajakBatch',
                'item_element' => 'Faktur',
                'fields' => [
                    'TaxInvoiceNumber' => 'tax_invoice_number',
                    'TaxDate' => 'tax_date',
                    'CounterpartyName' => 'counterparty_name',
                    'DPP' => 'dpp_idr',
                    'PPN' => 'ppn_idr',
                ],
            ],
            'is_active' => true,
            'consultant_approved_at' => null,
            'consultant_approved_by_name' => null,
            'consultant_license_ref' => null,
            'u6_verification_notes' => null,
        ];
    }

    /**
     * Template yang sudah disetujui konsultan (gerbang U6 lulus).
     */
    public function consultantApproved(): static
    {
        return $this->state(fn (): array => [
            'consultant_approved_at' => Carbon::now(),
            'consultant_approved_by_name' => fake()->name(),
            'consultant_license_ref' => 'KONS-' . fake()->unique()->numerify('######'),
            'u6_verification_notes' => 'Struktur dan kode transaksi telah diverifikasi terhadap skema DJP berjalan.',
        ]);
    }

    public function forType(string $exportType): static
    {
        return $this->state(fn (): array => ['export_type' => $exportType]);
    }
}
