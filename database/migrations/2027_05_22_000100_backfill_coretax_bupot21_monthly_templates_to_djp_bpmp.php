<?php

use App\Models\CoretaxExportTemplate;
use App\Services\Tax\CoretaxBpmpTemplate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;

/**
 * Templat PPh 21 bulanan tersimpan mengikuti berkas contoh resmi DJP BPMP (#1948).
 *
 * Hanya templat berformat lama buatan sendiri (`DaftarBuktiPotongPph21Bulanan`) yang diubah; templat dengan
 * akar elemen lain adalah milik pengguna dan tidak disentuh. Pada instalasi baru, migrasi
 * `2026_12_25_000013` sudah membuat templat berformat resmi sehingga tidak ada yang diubah di sini.
 *
 * Persetujuan U6 direset karena konsultan menyetujui struktur yang berbeda. Jejak persetujuan lama
 * ditambahkan ke `u6_verification_notes` tanpa menghapus catatan yang sudah ada, sedangkan batch yang
 * sudah selesai tetap membawa `consultant_signoff_ref` miliknya. Rollback memulihkan struktur lama,
 * tetapi persetujuannya tetap harus diberikan ulang.
 */
return new class extends Migration
{
    private const LEGACY_ROOT = 'DaftarBuktiPotongPph21Bulanan';

    public function up(): void
    {
        $definition = CoretaxBpmpTemplate::definition();

        foreach ($this->templatesWithRoot(self::LEGACY_ROOT) as $template) {
            $this->replaceFormat($template, $definition);
        }
    }

    public function down(): void
    {
        $officialRoot = CoretaxBpmpTemplate::definition()['mapping_config']['root_element'];

        foreach ($this->templatesWithRoot($officialRoot) as $template) {
            $this->replaceFormat($template, [
                'schema_version' => '2026.1',
                'xml_namespace' => 'urn:djp:coretax:bupot-pph21-bulanan:2026',
                'mapping_config' => [
                    'root_element' => self::LEGACY_ROOT,
                    'item_element' => 'BuktiPotong21',
                    'header' => ['schema_version', 'tax_period_month', 'tax_period_year', 'branch_npwp', 'branch_nitku', 'is_simulation'],
                    'fields' => [
                        'NamaPenerima' => 'name',
                        'Nik' => 'nik',
                        'Npwp' => 'npwp',
                        'StatusPtkp' => 'ptkp_status',
                        'KategoriTer' => 'ter_category',
                        'MetodePajak' => 'tax_calculation_method',
                        'MasaPajak' => 'period_month',
                        'TahunPajak' => 'period_year',
                        'PenghasilanBruto' => 'gross_income',
                        'PenghasilanKenaPajak' => 'taxable_gross',
                        'TunjanganPajak' => 'tax_allowance',
                        'Pph21Dipotong' => 'pph21_withheld',
                        'Pph21LebihBayar' => 'pph21_overpaid',
                        'StatusPph21' => 'pph21_status',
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
            ->where('export_type', CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML)
            ->where('mapping_config->root_element', $rootElement)
            ->get();
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function replaceFormat(CoretaxExportTemplate $template, array $definition): void
    {
        $notes = $template->u6_verification_notes;

        if ($template->isConsultantApproved()) {
            $notes = trim(sprintf(
                "%s\nPersetujuan U6 sebelumnya oleh %s (%s) pada %s berlaku untuk struktur templat versi %s.",
                $notes,
                $template->consultant_approved_by_name,
                $template->consultant_license_ref,
                $template->consultant_approved_at?->toDateString(),
                $template->schema_version,
            ));
        }

        $template->forceFill([
            'schema_version' => $definition['schema_version'],
            'xml_namespace' => $definition['xml_namespace'],
            'mapping_config' => $definition['mapping_config'],
            'consultant_approved_at' => null,
            'consultant_approved_by_name' => null,
            'consultant_license_ref' => null,
            'u6_verification_notes' => $notes,
        ])->save();
    }
};
