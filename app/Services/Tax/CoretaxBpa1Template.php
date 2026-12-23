<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;

/**
 * Templat Bukti Potong 1721-A1 pegawai tetap (BPA1) sesuai berkas contoh resmi DJP `bpa1.xml` (#1948).
 *
 * Satu sumber untuk seeder dan migrasi. Nama, urutan, dan tingkatan elemen mengikuti contoh resmi apa
 * adanya. Kunci daun merujuk baris {@see CoretaxBpa1Dataset}; bentuk simpulnya dijelaskan di
 * {@see CoretaxXmlExporter}.
 *
 * Nilai tetap di bawah adalah data yang belum disimpan ERP. Semuanya sejalan dengan perhitungan PPh 21 di
 * payroll, yang juga tidak memperhitungkan zakat, pemberi kerja lain, atau bukti potong sebelumnya.
 */
final class CoretaxBpa1Template
{
    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'code' => 'CTX-BUPOT21-A1-XML-2026',
            'name' => 'Bukti Potong 1721-A1 Tahunan (XML)',
            'export_type' => CoretaxExportTemplate::TYPE_BUPOT21_A1_XML,
            // DJP tidak memberi nomor versi pada contoh BPA1; ini versi pemetaan ERP setelah 2026.1.
            'schema_version' => '2026.2',
            'xml_namespace' => null,
            'mapping_config' => [
                'root_element' => 'A1Bulk',
                'root_attributes' => ['xmlns:xsi' => 'http://www.w3.org/2001/XMLSchema-instance'],
                'document' => [
                    'TIN' => 'header.branch_npwp',
                    'ListOfA1' => ['fields' => [
                        'A1' => ['each' => 'records', 'fields' => self::slipFields()],
                    ]],
                ],
            ],
            'is_active' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function slipFields(): array
    {
        return [
            // ERP belum menyimpan pemberi kerja lain; payroll memberi PTKP penuh seperti satu-satunya pemberi kerja.
            'WorkForSecondEmployer' => ['value' => 'No'],
            'TaxPeriodMonthStart' => 'tax_period_month_start',
            'TaxPeriodMonthEnd' => 'tax_period_month_end',
            'TaxPeriodYear' => 'tax_period_year',
            // ERP belum menyimpan kewarganegaraan dan paspor, sehingga semua karyawan ditulis Resident.
            'CounterpartOpt' => ['value' => 'Resident'],
            'CounterpartPassport' => ['nil' => true],
            'CounterpartTin' => 'counterpart_tin',
            'TaxExemptOpt' => 'tax_exemption_status',
            'StatusOfWithholding' => 'withholding_status',
            'CounterpartPosition' => 'position',
            // 21-100-01 = pegawai tetap. Payroll ERP tidak mencatat pensiunan (02) atau fasilitas daerah (32).
            'TaxObjectCode' => ['value' => '21-100-01'],
            // Hanya diisi untuk status Annualized (disetahunkan), yang tidak dihitung payroll ERP.
            'NumberOfMonths' => ['value' => '0'],
            'SalaryPensionJhtTht' => 'salary',
            'GrossUpOpt' => 'gross_up',
            'IncomeTaxBenefit' => 'income_tax_benefit',
            'OtherBenefit' => 'other_benefit',
            // ERP tidak memiliki kelompok komponen gaji untuk honorarium; nilainya ada di OtherBenefit.
            'Honorarium' => ['value' => '0'],
            'InsurancePaidByEmployer' => 'insurance_paid_by_employer',
            'Natura' => 'benefit_in_kind',
            'TantiemBonusThr' => 'thr_bonus',
            'PensionContributionJhtThtFee' => 'pension_contribution',
            // Payroll ERP tidak mencatat zakat sebagai pengurang penghasilan.
            'Zakat' => ['value' => '0'],
            // ERP belum menyimpan bukti potong pemberi kerja sebelumnya.
            'PrevWhTaxSlip' => ['nil' => true],
            // N/A = tanpa fasilitas. ERP belum menyimpan DTP atau fasilitas PPh 21 lain.
            'TaxCertificate' => ['value' => 'N/A'],
            // Petunjuk DJP: selalu 0. Coretax mengisinya sendiri dari BPMP yang sudah terbit.
            'Article21IncomeTax' => ['value' => '0'],
            'IDPlaceOfBusinessActivity' => 'withholder_idtku',
            'WithholdingDate' => 'withholding_date',
        ];
    }
}
