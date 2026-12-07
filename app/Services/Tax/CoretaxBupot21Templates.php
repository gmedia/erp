<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;

/**
 * Definisi template Coretax Bukti Potong PPh 21 karyawan (T3A-PR6, #1064).
 *
 * Satu sumber untuk migrasi dan seeder agar pemetaan tidak terduplikasi. Seluruh template dibuat
 * belum disetujui U6 (`consultant_approved_at = null`): produksi tertahan sampai konsultan pajak
 * menandatangani lewat endpoint approve-u6. Kunci `fields`/`field` merujuk kunci baris
 * {@see CoretaxBupot21Dataset}, bukan kolom tabel.
 */
final class CoretaxBupot21Templates
{
    private const HEADER = ['schema_version', 'tax_period_month', 'tax_period_year', 'branch_npwp', 'branch_nitku', 'is_simulation'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            [
                'code' => 'CTX-BUPOT21-BLN-XML-2026',
                'name' => 'Bukti Potong PPh 21 Bulanan (XML)',
                'export_type' => CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML,
                'schema_version' => '2026.1',
                'xml_namespace' => 'urn:djp:coretax:bupot-pph21-bulanan:2026',
                'mapping_config' => [
                    'root_element' => 'DaftarBuktiPotongPph21Bulanan',
                    'item_element' => 'BuktiPotong21',
                    'header' => self::HEADER,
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
                'is_active' => true,
            ],
            [
                'code' => 'CTX-BUPOT21-BLN-CSV-2026',
                'name' => 'Bukti Potong PPh 21 Bulanan (CSV)',
                'export_type' => CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_CSV,
                'schema_version' => '2026.1',
                'xml_namespace' => null,
                'mapping_config' => [
                    'delimiter' => ',',
                    'include_bom' => true,
                    'columns' => [
                        ['header' => 'Nama Penerima', 'field' => 'name'],
                        ['header' => 'NIK', 'field' => 'nik'],
                        ['header' => 'NPWP', 'field' => 'npwp'],
                        ['header' => 'Status PTKP', 'field' => 'ptkp_status'],
                        ['header' => 'Kategori TER', 'field' => 'ter_category'],
                        ['header' => 'Metode Pajak', 'field' => 'tax_calculation_method'],
                        ['header' => 'Masa Pajak', 'field' => 'period_month'],
                        ['header' => 'Tahun Pajak', 'field' => 'period_year'],
                        ['header' => 'Penghasilan Bruto', 'field' => 'gross_income'],
                        ['header' => 'Penghasilan Kena Pajak', 'field' => 'taxable_gross'],
                        ['header' => 'Tunjangan Pajak', 'field' => 'tax_allowance'],
                        ['header' => 'PPh 21 Dipotong', 'field' => 'pph21_withheld'],
                        ['header' => 'PPh 21 Lebih Bayar', 'field' => 'pph21_overpaid'],
                        ['header' => 'Status PPh 21', 'field' => 'pph21_status'],
                    ],
                ],
                'is_active' => true,
            ],
            [
                'code' => 'CTX-BUPOT21-A1-XML-2026',
                'name' => 'Bukti Potong 1721-A1 Tahunan (XML)',
                'export_type' => CoretaxExportTemplate::TYPE_BUPOT21_A1_XML,
                'schema_version' => '2026.1',
                'xml_namespace' => 'urn:djp:coretax:bupot-1721-a1:2026',
                'mapping_config' => [
                    'root_element' => 'DaftarBuktiPotong1721A1',
                    'item_element' => 'BuktiPotong1721A1',
                    'header' => self::HEADER,
                    'fields' => [
                        'NamaPenerima' => 'name',
                        'Nik' => 'nik',
                        'Npwp' => 'npwp',
                        'StatusPtkp' => 'ptkp_status',
                        'MasaPerolehanAwal' => 'period_start_month',
                        'MasaPerolehanAkhir' => 'period_end_month',
                        'TahunPajak' => 'period_year',
                        'PenghasilanBrutoSetahun' => 'gross_income',
                        'PenghasilanKenaPajak' => 'taxable_gross',
                        'IuranJhtJpKaryawan' => 'employee_jht_jp',
                        'Pph21DipotongSetahun' => 'pph21_withheld',
                        'Pph21LebihBayar' => 'pph21_overpaid',
                        'StatusPph21' => 'pph21_status',
                    ],
                ],
                'is_active' => true,
            ],
        ];
    }
}
