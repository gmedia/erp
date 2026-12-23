<?php

use App\Models\CoretaxExportTemplate;
use App\Services\Tax\CoretaxVatOutputTemplate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;

/**
 * Templat Faktur Pajak Keluaran tersimpan mengikuti berkas resmi DJP Faktur PK v1.4 (#1948).
 *
 * Hanya templat berformat lama buatan sendiri (`DaftarFakturPajakKeluaran`) yang diubah; templat
 * dengan akar elemen lain adalah milik pengguna dan tidak disentuh. Instalasi baru tidak punya baris
 * pada tahap ini dan langsung mendapat format resmi dari seeder.
 *
 * Persetujuan U6 direset karena konsultan menyetujui struktur yang berbeda. Jejak persetujuan lama
 * disimpan di `u6_verification_notes`, sedangkan batch yang sudah selesai tetap membawa
 * `consultant_signoff_ref` miliknya. Rollback memulihkan struktur lama, tetapi persetujuannya tetap
 * harus diberikan ulang.
 */
return new class extends Migration
{
    private const LEGACY_ROOT = 'DaftarFakturPajakKeluaran';

    public function up(): void
    {
        $definition = CoretaxVatOutputTemplate::definition();

        foreach ($this->templatesWithRoot(self::LEGACY_ROOT) as $template) {
            $this->replaceFormat($template, $definition);
        }
    }

    public function down(): void
    {
        $officialRoot = CoretaxVatOutputTemplate::definition()['mapping_config']['root_element'];

        foreach ($this->templatesWithRoot($officialRoot) as $template) {
            $this->replaceFormat($template, [
                'schema_version' => '2026.1',
                'xml_namespace' => 'urn:djp:coretax:faktur-keluaran:2026',
                'mapping_config' => [
                    'root_element' => self::LEGACY_ROOT,
                    'item_element' => 'FakturPajak',
                    'header' => ['schema_version', 'tax_period_month', 'tax_period_year', 'branch_npwp', 'branch_nitku', 'is_simulation'],
                    'fields' => [
                        'NomorFaktur' => 'tax_invoice_number',
                        'KodeTransaksi' => 'transaction_code',
                        'TanggalFaktur' => 'tax_date',
                        'NamaPembeli' => 'counterparty_name',
                        'NpwpPembeli' => 'counterparty_npwp_16',
                        'NitkuPembeli' => 'counterparty_nitku_22',
                        'Dpp' => 'dpp_idr',
                        'Ppn' => 'ppn_idr',
                        'PpnBm' => 'ppnbm_idr',
                    ],
                ],
            ]);
        }
    }

    /**
     * @return Collection<int, CoretaxExportTemplate>
     */
    private function templatesWithRoot(string $rootElement): Collection
    {
        return CoretaxExportTemplate::query()
            ->where('export_type', CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML)
            ->where('mapping_config->root_element', $rootElement)
            ->get();
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function replaceFormat(CoretaxExportTemplate $template, array $definition): void
    {
        $previousApproval = $template->isConsultantApproved()
            ? sprintf(
                'Persetujuan U6 sebelumnya oleh %s (%s) pada %s berlaku untuk struktur templat versi %s.',
                $template->consultant_approved_by_name,
                $template->consultant_license_ref,
                $template->consultant_approved_at?->toDateString(),
                $template->schema_version,
            )
            : $template->u6_verification_notes;

        $template->forceFill([
            'schema_version' => $definition['schema_version'],
            'xml_namespace' => $definition['xml_namespace'],
            'mapping_config' => $definition['mapping_config'],
            'consultant_approved_at' => null,
            'consultant_approved_by_name' => null,
            'consultant_license_ref' => null,
            'u6_verification_notes' => $previousApproval,
        ])->save();
    }
};
