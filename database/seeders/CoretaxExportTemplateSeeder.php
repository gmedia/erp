<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\CoretaxExportTemplate;
use App\Services\Tax\CoretaxBupot21Templates;
use Illuminate\Database\Seeder;

/**
 * Konfigurasi awal template ekspor Coretax berversi (T1A-PR6, blueprint §2 #3).
 *
 * Nilai di sini hanya titik awal yang dapat diubah admin/konsultan lewat data. Setiap template
 * dibuat belum disetujui U6 (`consultant_approved_at = null`) sehingga produksi tertahan sampai
 * konsultan menandatangani melalui endpoint approve-u6.
 *
 * Idempoten: `firstOrCreate` berdasarkan `code` dan hanya mengisi kolom teknis saat dibuat.
 * Baris yang sudah ada tidak ditimpa, sehingga persetujuan U6 dan pemetaan yang dikustomisasi
 * tetap dipertahankan saat di-seed ulang.
 */
class CoretaxExportTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $companyId = Company::query()->orderBy('id')->value('id');

        foreach ($this->templates() as $template) {
            CoretaxExportTemplate::query()->firstOrCreate(
                ['code' => $template['code']],
                [...$template, 'company_id' => $companyId],
            );
        }

        // Template Bukti Potong PPh 21 karyawan (T3A-PR6, #1064): firstOrCreate agar mapping_config,
        // is_active, dan jejak persetujuan U6 yang sudah disesuaikan tidak pernah ditimpa.
        foreach (CoretaxBupot21Templates::definitions() as $definition) {
            CoretaxExportTemplate::query()->firstOrCreate(
                ['code' => $definition['code']],
                [...$definition, 'company_id' => $companyId],
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function templates(): array
    {
        return [
            [
                'code' => 'CTX-VAT-OUT-XML-2026',
                'name' => 'Faktur Pajak Keluaran (XML)',
                'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
                'schema_version' => '2026.1',
                'xml_namespace' => 'urn:djp:coretax:faktur-keluaran:2026',
                'mapping_config' => [
                    'root_element' => 'DaftarFakturPajakKeluaran',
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
                'is_active' => true,
            ],
            [
                'code' => 'CTX-VAT-IN-CSV-2026',
                'name' => 'Faktur Pajak Masukan (CSV)',
                'export_type' => CoretaxExportTemplate::TYPE_VAT_INPUT_CSV,
                'schema_version' => '2026.1',
                'xml_namespace' => null,
                'mapping_config' => [
                    'delimiter' => ',',
                    'include_bom' => true,
                    'columns' => [
                        ['header' => 'Nomor Faktur', 'field' => 'tax_invoice_number'],
                        ['header' => 'Kode Transaksi', 'field' => 'transaction_code'],
                        ['header' => 'Tanggal Faktur', 'field' => 'tax_date'],
                        ['header' => 'Nama Penjual', 'field' => 'counterparty_name'],
                        ['header' => 'NPWP Penjual', 'field' => 'counterparty_npwp_16'],
                        ['header' => 'DPP', 'field' => 'dpp_idr'],
                        ['header' => 'PPN', 'field' => 'ppn_idr'],
                        ['header' => 'PPnBM', 'field' => 'ppnbm_idr'],
                    ],
                ],
                'is_active' => true,
            ],
            [
                'code' => 'CTX-NOTA-RETUR-XML-2026',
                'name' => 'Nota Retur (XML)',
                'export_type' => CoretaxExportTemplate::TYPE_NOTA_RETUR_XML,
                'schema_version' => '2026.1',
                'xml_namespace' => 'urn:djp:coretax:nota-retur:2026',
                'mapping_config' => [
                    'root_element' => 'DaftarNotaRetur',
                    'item_element' => 'NotaRetur',
                    'header' => ['schema_version', 'tax_period_month', 'tax_period_year', 'branch_npwp', 'branch_nitku', 'is_simulation'],
                    'fields' => [
                        'NomorNotaRetur' => 'tax_invoice_number',
                        'NomorFakturAsal' => 'replacedTaxInvoice.tax_invoice_number',
                        'TanggalNotaRetur' => 'tax_date',
                        'NamaPembeli' => 'counterparty_name',
                        'NpwpPembeli' => 'counterparty_npwp_16',
                        'Dpp' => 'dpp_idr',
                        'Ppn' => 'ppn_idr',
                    ],
                ],
                'is_active' => true,
            ],
            [
                'code' => 'CTX-BUPOT-PPH-XML-2026',
                'name' => 'Bukti Potong PPh (XML)',
                'export_type' => CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML,
                'schema_version' => '2026.1',
                'xml_namespace' => 'urn:djp:coretax:bupot-pph:2026',
                'mapping_config' => [
                    'root_element' => 'DaftarBuktiPotongPph',
                    'item_element' => 'BuktiPotong',
                    'header' => ['schema_version', 'tax_period_month', 'tax_period_year', 'branch_npwp', 'branch_nitku', 'is_simulation'],
                    'fields' => [
                        'NomorBuktiPotong' => 'slip_number',
                        'TanggalBuktiPotong' => 'slip_date',
                        'JenisPajak' => 'taxRule.tax_type',
                        'NamaPihak' => 'counterparty_name',
                        'NpwpPihak' => 'counterparty_npwp_16',
                        'NitkuPihak' => 'counterparty_nitku_22',
                        'DasarPengenaan' => 'dpp_amount',
                        'TarifPersen' => 'rate_percent_snapshot',
                        'JumlahPajak' => 'withholding_amount_idr',
                    ],
                ],
                'is_active' => true,
            ],
            [
                'code' => 'CTX-BUPOT-PPH-CSV-2026',
                'name' => 'Rekapitulasi Bukti Potong PPh (CSV)',
                'export_type' => CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_CSV,
                'schema_version' => '2026.1',
                'xml_namespace' => null,
                'mapping_config' => [
                    'delimiter' => ',',
                    'include_bom' => true,
                    'columns' => [
                        ['header' => 'Nomor Bukti Potong', 'field' => 'slip_number'],
                        ['header' => 'Tanggal', 'field' => 'slip_date'],
                        ['header' => 'Jenis Pajak', 'field' => 'taxRule.tax_type'],
                        ['header' => 'Nama Pihak', 'field' => 'counterparty_name'],
                        ['header' => 'NPWP Pihak', 'field' => 'counterparty_npwp_16'],
                        ['header' => 'Dasar Pengenaan', 'field' => 'dpp_amount'],
                        ['header' => 'Tarif (%)', 'field' => 'rate_percent_snapshot'],
                        ['header' => 'Jumlah Pajak', 'field' => 'withholding_amount_idr'],
                    ],
                ],
                'is_active' => true,
            ],
            [
                'code' => 'CTX-VAT-DIGUNGGUNG-XML-2026',
                'name' => 'Faktur Pajak Digunggung Ritel (XML)',
                'export_type' => CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML,
                'schema_version' => '2026.1',
                'xml_namespace' => 'urn:djp:coretax:faktur-digunggung:2026',
                'mapping_config' => [
                    'root_element' => 'DaftarFakturPajakDigunggung',
                    'item_element' => 'FakturPajakDigunggung',
                    'header' => ['schema_version', 'tax_period_month', 'tax_period_year', 'branch_npwp', 'branch_nitku', 'is_simulation'],
                    'fields' => [
                        'KodeAturanPajak' => 'tax_rule_id',
                        'DppBruto' => 'gross_dpp',
                        'PpnBruto' => 'gross_vat',
                        'DppNetto' => 'net_dpp',
                        'PpnNetto' => 'net_vat',
                    ],
                ],
                'is_active' => true,
            ],
            [
                'code' => 'CTX-VAT-DIGUNGGUNG-CSV-2026',
                'name' => 'Faktur Pajak Digunggung Ritel (CSV)',
                'export_type' => CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_CSV,
                'schema_version' => '2026.1',
                'xml_namespace' => null,
                'mapping_config' => [
                    'delimiter' => ',',
                    'include_bom' => true,
                    'columns' => [
                        ['header' => 'Kode Aturan Pajak', 'field' => 'tax_rule_id'],
                        ['header' => 'DPP Bruto', 'field' => 'gross_dpp'],
                        ['header' => 'PPN Bruto', 'field' => 'gross_vat'],
                        ['header' => 'DPP Netto', 'field' => 'net_dpp'],
                        ['header' => 'PPN Netto', 'field' => 'net_vat'],
                    ],
                ],
                'is_active' => true,
            ],
        ];
    }
}
