<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;

/**
 * Templat Bukti Potong PPh 21 Bulanan Pegawai Tetap (BPMP) sesuai berkas contoh resmi DJP `bpmp.xml` (#1948).
 *
 * Satu sumber untuk seeder dan migrasi. Nama, urutan, dan tingkatan elemen mengikuti contoh resmi apa
 * adanya. Kunci daun merujuk baris {@see CoretaxBpmpDataset}; bentuk simpulnya dijelaskan di
 * {@see CoretaxXmlExporter}.
 *
 * Penerima selain pegawai tetap dilaporkan lewat BP21 (`Bp21Bulk`), berkas DJP lain yang meminta kode
 * objek pajak per penerima, norma penghasilan, dan dokumen dasar pemotongan. ERP belum menyimpan data
 * itu, sehingga BP21 tidak dibuat di sini.
 */
final class CoretaxBpmpTemplate
{
    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'code' => 'CTX-BUPOT21-BLN-XML-2026',
            'name' => 'Bukti Potong PPh 21 Bulanan (XML)',
            'export_type' => CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML,
            // DJP tidak memberi nomor versi pada contoh BPMP; ini versi pemetaan ERP setelah 2026.1.
            'schema_version' => '2026.2',
            'xml_namespace' => null,
            'mapping_config' => [
                'root_element' => 'MmPayrollBulk',
                'root_attributes' => ['xmlns:xsi' => 'http://www.w3.org/2001/XMLSchema-instance'],
                'document' => [
                    'TIN' => 'header.branch_npwp',
                    'ListOfMmPayroll' => ['fields' => [
                        'MmPayroll' => ['each' => 'records', 'fields' => self::payrollFields()],
                    ]],
                ],
            ],
            'is_active' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payrollFields(): array
    {
        return [
            'TaxPeriodMonth' => 'tax_period_month',
            'TaxPeriodYear' => 'tax_period_year',
            // ERP belum menyimpan kewarganegaraan dan paspor, sehingga semua karyawan ditulis Resident.
            'CounterpartOpt' => ['value' => 'Resident'],
            'CounterpartPassport' => ['nil' => true],
            'CounterpartTin' => 'counterpart_tin',
            'StatusTaxExemption' => 'tax_exemption_status',
            'Position' => 'position',
            // N/A = tanpa fasilitas. ERP belum menyimpan DTP atau fasilitas PPh 21 lain.
            'TaxCertificate' => ['value' => 'N/A'],
            // 21-100-01 = pegawai tetap. Payroll ERP tidak mencatat pensiunan (02) atau fasilitas daerah (32).
            'TaxObjectCode' => ['value' => '21-100-01'],
            'Gross' => 'gross',
            'Rate' => 'rate',
            'IDPlaceOfBusinessActivity' => 'withholder_idtku',
            'WithholdingDate' => 'withholding_date',
        ];
    }
}
