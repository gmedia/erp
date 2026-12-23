<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;

/**
 * Templat Retur Faktur Pajak Masukan sesuai berkas resmi DJP `Sample Retur Faktur PM Template v.1.1.xml` (#1948).
 *
 * Satu sumber untuk seeder dan migrasi. Nama, urutan, dan tingkatan elemen mengikuti contoh resmi apa
 * adanya. Kunci daun merujuk baris {@see CoretaxReturPmDataset}; bentuk simpulnya dijelaskan di
 * {@see CoretaxXmlExporter}.
 *
 * Berkas ini diisi oleh pembeli: `TIN` adalah NPWP cabang yang meretur dan `SellerTIN` NPWP pemasoknya.
 * Retur penjualan tidak ditulis di sini, karena pelangganlah yang membuat returnya di Coretax.
 */
final class CoretaxReturPmTemplate
{
    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'code' => 'CTX-NOTA-RETUR-XML-2026',
            'name' => 'Nota Retur (XML)',
            'export_type' => CoretaxExportTemplate::TYPE_NOTA_RETUR_XML,
            'schema_version' => '1.1',
            'xml_namespace' => null,
            'mapping_config' => [
                'root_element' => 'InputTaxInvoiceReturn',
                'document' => [
                    'TIN' => 'header.branch_npwp',
                    'InputReturnDataList' => ['fields' => [
                        'InputReturnData' => ['each' => 'records', 'fields' => self::returnFields()],
                    ]],
                ],
                // PMK 131/2024: PPN yang dicatat 11% dihitung dari DPP nilai lain 11/12. Tanggal berlaku tidak
                // perlu diperiksa, karena nomor faktur 17 digit baru ada sejak aturan itu berlaku.
                'vat_rate_conversion' => ['from_rate' => '11', 'dpp_numerator' => '11', 'dpp_denominator' => '12'],
                'default_unit_code' => CoretaxUnitCodes::OTHER,
                'unit_codes' => CoretaxUnitCodes::map(),
            ],
            'is_active' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function returnFields(): array
    {
        return [
            'TransactionDocumentData' => ['fields' => [
                'InvoiceNumber' => 'invoice_number',
                'SellerTIN' => 'seller_tin',
                'ReturnDate' => 'return_date',
                'ReturnTaxBase' => 'total_tax_base',
                'ReturnOtherTaxBase' => 'total_other_tax_base',
                'ReturnVAT' => 'total_vat',
                'ReturnSTLG' => ['value' => '0'],
            ]],
            'TransactionDetailsData' => ['fields' => [
                'Rows' => ['each' => 'goods', 'fields' => self::goodsFields()],
                // Petunjuk DJP: isian FooterRow sama dengan total di TransactionDocumentData.
                'FooterRow' => ['fields' => [
                    'ReturnTaxBaseTotal' => 'total_tax_base',
                    'ReturnOtherTaxBaseTotal' => 'total_other_tax_base',
                    'ReturnVATTotal' => 'total_vat',
                    'ReturnSTLGTotal' => ['value' => '0'],
                ]],
            ]],
        ];
    }

    /**
     * PPnBM selalu `0`: ERP belum menyimpan tarif PPnBM per barang, dan nota retur ber-PPnBM ditolak dataset.
     *
     * @return array<string, mixed>
     */
    private static function goodsFields(): array
    {
        return [
            'Type' => 'type',
            'Name' => 'name',
            'Code' => ['value' => '000000'],
            'Quantity' => 'quantity',
            'Unit' => 'unit',
            'UnitPrice' => 'unit_price',
            'STLGRate' => ['value' => '0'],
            'ReturnQuantity' => 'return_quantity',
            'ReturnDiscount' => 'return_discount',
            'ReturnTaxBase' => 'return_tax_base',
            'ReturnOtherTaxBase' => 'return_other_tax_base',
            'ReturnOtherTaxBaseCheck' => 'uses_other_tax_base',
            'ReturnVAT' => 'return_vat',
            'ReturnSTLG' => ['value' => '0'],
        ];
    }
}
