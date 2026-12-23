<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;

/**
 * Templat Faktur Pajak Keluaran sesuai berkas resmi DJP `Sample Faktur PK Template v.1.4.xml` (#1948).
 *
 * Satu sumber untuk seeder dan migrasi. Nama, urutan, dan tingkatan elemen mengikuti contoh resmi apa
 * adanya, termasuk ejaan DJP `BuyerAdress` (satu huruf d). Kunci daun merujuk baris
 * {@see CoretaxVatOutputDataset}; bentuk simpulnya dijelaskan di {@see CoretaxXmlExporter}.
 *
 * Kode satuan dan aturan DPP nilai lain disimpan sebagai data agar dapat disesuaikan konsultan
 * tanpa deployment, sama seperti pemetaan templat lain.
 */
final class CoretaxVatOutputTemplate
{
    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'code' => 'CTX-VAT-OUT-XML-2026',
            'name' => 'Faktur Pajak Keluaran (XML)',
            'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
            'schema_version' => '1.4',
            'xml_namespace' => null,
            'mapping_config' => [
                'root_element' => 'TaxInvoiceBulk',
                'root_attributes' => [
                    'xmlns:xsi' => 'http://www.w3.org/2001/XMLSchema-instance',
                    'xsi:noNamespaceSchemaLocation' => 'TaxInvoice.xsd',
                ],
                'document' => [
                    'TIN' => 'header.branch_npwp',
                    'ListOfTaxInvoice' => ['fields' => [
                        'TaxInvoice' => ['each' => 'records', 'fields' => self::invoiceFields()],
                    ]],
                ],
                // PMK 131/2024: PPN yang dicatat 11% ditulis sebagai tarif 12% atas DPP nilai lain 11/12.
                'vat_rate_conversion' => [
                    'from_rate' => '11',
                    'vat_rate' => '12',
                    'dpp_numerator' => '11',
                    'dpp_denominator' => '12',
                    'effective_from' => '2025-01-01',
                ],
                // Dipakai hanya bila kode transaksi faktur kosong: 04 = DPP nilai lain, 01 = DPP penuh.
                'default_transaction_codes' => ['other_tax_base' => '04', 'full_tax_base' => '01'],
                'default_unit_code' => CoretaxUnitCodes::OTHER,
                'unit_codes' => CoretaxUnitCodes::map(),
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
            'TaxInvoiceDate' => 'tax_date',
            // Impor XML DJP hanya menerima faktur normal; penggantian dilakukan di portal Coretax.
            'TaxInvoiceOpt' => ['value' => 'Normal'],
            'TrxCode' => 'transaction_code',
            'AddInfo' => ['value' => null],
            'CustomDoc' => ['value' => null],
            'CustomDocMonthYear' => ['value' => null],
            'RefDesc' => 'reference',
            'FacilityStamp' => ['value' => null],
            'SellerIDTKU' => 'seller_idtku',
            'BuyerTin' => 'buyer_tin',
            'BuyerDocument' => 'buyer_document',
            // Contoh DJP menulis IND (India); daftar kode negara DJP memakai IDN untuk Indonesia.
            'BuyerCountry' => ['value' => 'IDN'],
            'BuyerDocumentNumber' => 'buyer_document_number',
            'BuyerName' => 'buyer_name',
            'BuyerAdress' => 'buyer_address',
            'BuyerEmail' => 'buyer_email',
            'BuyerIDTKU' => 'buyer_idtku',
            'ListOfGoodService' => ['fields' => [
                'GoodService' => ['each' => 'goods', 'fields' => [
                    'Opt' => 'opt',
                    'Code' => ['value' => '000000'],
                    'Name' => 'name',
                    'Unit' => 'unit',
                    'Price' => 'price',
                    'Qty' => 'quantity',
                    'TotalDiscount' => 'discount',
                    'TaxBase' => 'tax_base',
                    'OtherTaxBase' => 'other_tax_base',
                    'VATRate' => 'vat_rate',
                    'VAT' => 'vat',
                    'STLGRate' => 'stlg_rate',
                    'STLG' => 'stlg',
                ]],
            ]],
        ];
    }
}
