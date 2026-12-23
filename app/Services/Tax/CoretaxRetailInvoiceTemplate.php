<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;

/**
 * Templat PPN Digunggung sesuai berkas contoh resmi DJP `SPT PPN DIgunggung.xml` (#1948).
 *
 * Satu sumber untuk seeder dan migrasi. Nama, urutan, dan tingkatan elemen mengikuti contoh resmi apa
 * adanya. Kunci daun merujuk baris {@see CoretaxRetailInvoiceDataset}; bentuk simpulnya dijelaskan di
 * {@see CoretaxXmlExporter}.
 *
 * Setiap baris adalah total banyak transaksi, jadi tidak punya satu pembeli. Baris total di contoh data
 * templat Excel DJP v1.2 memakai `NIK` enam belas nol. Tanda `-` sebagai nama bukan dari contoh DJP,
 * melainkan kebiasaan pelaporan yang masih perlu dipastikan konsultan pajak.
 */
final class CoretaxRetailInvoiceTemplate
{
    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'code' => 'CTX-VAT-DIGUNGGUNG-XML-2026',
            'name' => 'Faktur Pajak Digunggung Ritel (XML)',
            'export_type' => CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML,
            // DJP tidak memberi nomor versi pada contoh XML ini; ini versi pemetaan ERP setelah 2026.1.
            'schema_version' => '2026.2',
            'xml_namespace' => null,
            'mapping_config' => [
                'root_element' => 'RetailInvoiceBulk',
                'root_attributes' => [
                    'xmlns:xsi' => 'http://www.w3.org/2001/XMLSchema-instance',
                    'xsi:noNamespaceSchemaLocation' => 'schema.xsd',
                ],
                'document' => [
                    'TIN' => 'header.branch_npwp',
                    'TaxPeriodMonth' => 'header.tax_period_month',
                    'TaxPeriodYear' => 'header.tax_period_year',
                    'ListOfRetailInvoice' => ['fields' => [
                        'RetailInvoice' => ['each' => 'records', 'fields' => self::invoiceFields()],
                    ]],
                ],
                // PMK 131/2024: PPN yang dicatat 11% dihitung dari DPP nilai lain 11/12. Tanggal berlaku tidak
                // perlu diperiksa, karena Coretax baru menerima masa pajak sejak aturan itu berlaku.
                'vat_rate_conversion' => ['from_rate' => '11', 'dpp_numerator' => '11', 'dpp_denominator' => '12'],
            ],
            'is_active' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function invoiceFields(): array
    {
        return [
            // Normal = SPT Induk I.A.5. Kode 07, 08, dan NoVAT ditolak dataset karena ERP belum menyimpannya.
            'TrxCode' => ['value' => 'Normal'],
            'BuyerName' => ['value' => '-'],
            'BuyerIdOpt' => ['value' => 'NIK'],
            'BuyerIdNumber' => ['value' => '0000000000000000'],
            'GoodServiceOpt' => 'good_service',
            'SerialNo' => 'serial_no',
            'TransactionDate' => 'transaction_date',
            'TaxBaseSellingPrice' => 'selling_price',
            'OtherTaxBaseSellingPrice' => 'other_tax_base',
            'VAT' => 'vat',
            // Kasir hanya memungut PPN keluaran, jadi PPnBM selalu nol.
            'STLG' => ['value' => '0'],
            'Info' => ['value' => null],
        ];
    }
}
