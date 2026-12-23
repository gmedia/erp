<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;

/**
 * Templat Bukti Potong PPh Unifikasi dalam negeri (BPPU) sesuai berkas contoh resmi DJP `bppu.xml` (#1948).
 *
 * Satu sumber untuk seeder dan migrasi. Nama, urutan, dan tingkatan elemen mengikuti contoh resmi apa
 * adanya. Kunci daun merujuk baris {@see CoretaxBppuDataset}; bentuk simpulnya dijelaskan di
 * {@see CoretaxXmlExporter}.
 *
 * Penerima luar negeri dilaporkan lewat BPNR (`BPNRBulk`), berkas DJP lain yang meminta negara, TIN asing,
 * dan norma penghasilan. ERP belum menyimpan data itu, sehingga BPNR tidak dibuat di sini.
 */
final class CoretaxBppuTemplate
{
    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'code' => 'CTX-BUPOT-PPH-XML-2026',
            'name' => 'Bukti Potong PPh (XML)',
            'export_type' => CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML,
            // DJP tidak memberi nomor versi pada contoh BPPU; ini versi pemetaan ERP setelah 2026.1.
            'schema_version' => '2026.2',
            'xml_namespace' => null,
            'mapping_config' => [
                'root_element' => 'BpuBulk',
                'root_attributes' => ['xmlns:xsi' => 'http://www.w3.org/2001/XMLSchema-instance'],
                'document' => [
                    'TIN' => 'header.branch_npwp',
                    'ListOfBpu' => ['fields' => [
                        'Bpu' => ['each' => 'records', 'fields' => self::slipFields()],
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
            'TaxPeriodMonth' => 'tax_period_month',
            'TaxPeriodYear' => 'tax_period_year',
            'CounterpartTin' => 'counterpart_tin',
            'IDPlaceOfBusinessActivityOfIncomeRecipient' => 'counterpart_idtku',
            // N/A = tanpa fasilitas. ERP belum menyimpan SKB, DTP, atau surat keterangan PP 23/55.
            'TaxCertificate' => ['value' => 'N/A'],
            'TaxObjectCode' => 'tax_object_code',
            'TaxBase' => 'tax_base',
            'Rate' => 'rate',
            // Dokumen dasar pemotongan di ERP selalu tagihan pemasok (kode DJP untuk surat tagihan).
            'Document' => ['value' => 'CommercialInvoice'],
            'DocumentNumber' => 'document_number',
            'DocumentDate' => 'document_date',
            'IDPlaceOfBusinessActivity' => 'withholder_idtku',
            // Opsi pembayaran dan nomor SP2D hanya diisi oleh instansi pemerintah.
            'GovTreasurerOpt' => ['value' => 'N/A'],
            'SP2DNumber' => ['nil' => true],
            'WithholdingDate' => 'withholding_date',
        ];
    }
}
