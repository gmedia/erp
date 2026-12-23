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
                'default_unit_code' => 'UM.0033',
                'unit_codes' => self::unitCodes(),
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

    /**
     * Nama atau simbol satuan ERP (huruf kecil) => kode satuan ukur DJP (referensi Faktur PK v1.6.1).
     * Satuan yang tidak dikenal memakai `default_unit_code` (Lainnya), bukan tebakan.
     *
     * @return array<string, string>
     */
    private static function unitCodes(): array
    {
        $aliases = [
            'UM.0001' => ['metrik ton', 'ton'],
            'UM.0002' => ['wet ton', 'wmt'],
            'UM.0003' => ['kilogram', 'kg'],
            'UM.0004' => ['gram', 'gr'],
            'UM.0005' => ['karat'],
            'UM.0006' => ['kiloliter', 'kl'],
            'UM.0007' => ['liter', 'ltr'],
            'UM.0008' => ['barrel', 'bbl'],
            'UM.0009' => ['mmbtu'],
            'UM.0010' => ['ampere'],
            'UM.0011' => ['sentimeter kubik', 'cm³', 'cm3'],
            'UM.0012' => ['meter persegi', 'm²', 'm2'],
            'UM.0013' => ['meter'],
            'UM.0014' => ['inci', 'inch'],
            'UM.0015' => ['sentimeter', 'cm'],
            'UM.0016' => ['yard'],
            'UM.0017' => ['lusin'],
            'UM.0018' => ['unit'],
            'UM.0019' => ['set', 'perangkat'],
            'UM.0020' => ['lembar', 'lbr'],
            'UM.0021' => ['piece', 'buah', 'pcs'],
            'UM.0022' => ['boks', 'box', 'kotak'],
            'UM.0023' => ['tahun'],
            'UM.0024' => ['bulan'],
            'UM.0025' => ['minggu'],
            'UM.0026' => ['hari'],
            'UM.0027' => ['jam'],
            'UM.0028' => ['menit'],
            'UM.0029' => ['persen', '%'],
            'UM.0030' => ['kegiatan'],
            'UM.0031' => ['laporan'],
            'UM.0032' => ['bahan'],
            'UM.0034' => ['meter kubik', 'm³', 'm3'],
            'UM.0035' => ['sentimeter persegi', 'cm²', 'cm2'],
            'UM.0036' => ['drum'],
            'UM.0037' => ['karton'],
            'UM.0038' => ['kwh'],
            'UM.0039' => ['roll', 'rol'],
        ];

        $codes = [];

        foreach ($aliases as $code => $labels) {
            $codes += array_fill_keys($labels, $code);
        }

        return $codes;
    }
}
