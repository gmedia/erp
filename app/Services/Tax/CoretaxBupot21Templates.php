<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;

/**
 * Definisi template Coretax Bukti Potong PPh 21 karyawan (T3A-PR6, #1064).
 *
 * Satu sumber untuk migrasi dan seeder agar pemetaan tidak terduplikasi. Seluruh template dibuat
 * belum disetujui U6 (`consultant_approved_at = null`): produksi tertahan sampai konsultan pajak
 * menandatangani lewat endpoint approve-u6. Kunci `fields`/`field` merujuk kunci baris
 * {@see CoretaxBupot21Dataset}, bukan kolom tabel. XML bulanan dan 1721-A1 mengikuti contoh resmi DJP
 * ({@see CoretaxBpmpTemplate}, {@see CoretaxBpa1Template}); CSV adalah rekap berformat ERP.
 */
final class CoretaxBupot21Templates
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            CoretaxBpmpTemplate::definition(),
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
            CoretaxBpa1Template::definition(),
        ];
    }
}
