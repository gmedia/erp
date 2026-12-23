<?php

namespace App\Services\Tax;

use DOMElement;

/**
 * Pembanding struktur XML Coretax dengan berkas contoh resmi DJP (#1948).
 *
 * Contoh resmi adalah satu-satunya acuan: nama, urutan, dan tingkatan elemen harus sama persis, tanpa
 * skema buatan sendiri yang dapat menyimpang dari DJP. Isi elemen diperiksa terhadap format kolom
 * templat DJP (petunjuk pengisian Faktur PK, Retur PM, Digunggung, BPPU, BPMP, dan BPA1). Pesan tidak
 * pernah memuat nilai (NPWP/NIK/NITKU).
 */
final class CoretaxOfficialSampleComparator
{
    /** Anak elemen berawalan ini berulang, mis. `ListOfTaxInvoice` berisi banyak `TaxInvoice`. */
    private const LIST_PREFIX = 'ListOf';

    /**
     * Elemen Retur PM yang anaknya berulang tanpa awalan `ListOf`. Anak lainnya tetap satu kali, mis.
     * satu `FooterRow` setelah semua `Rows`.
     *
     * @var array<string, string>
     */
    private const REPEATED_CHILDREN = [
        'InputReturnDataList' => 'InputReturnData',
        'TransactionDetailsData' => 'Rows',
    ];

    private const XSI_NAMESPACE = 'http://www.w3.org/2001/XMLSchema-instance';

    private const AMOUNT = '/\A\d+(\.\d{1,2})?\z/';

    private const DATE = '/\A\d{4}-\d{2}-\d{2}\z/';

    private const IDTKU = '/\A\d{22}\z/';

    private const FILLED = '/\S/';

    private const MONTH = '/\A([1-9]|1[0-2])\z/';

    private const YES_NO = '/\A(Yes|No)\z/';

    private const TAX_EXEMPTION_STATUS = '/\A(TK|K|HB)\/[0-3]\z/';

    private const TIN = '/\A\d{16}\z/';

    private const GOODS_OR_SERVICE = '/\A[AB]\z/';

    /**
     * Elemen tanpa entri boleh berisi teks apa pun. Kunci `Induk/Elemen` menang atas `Elemen`, untuk nama
     * yang isinya berbeda antar templat (mis. `TrxCode` Digunggung dan Faktur PK).
     *
     * `TIN` kosong hanya terjadi pada simulasi tanpa dokumen; begitu ada dokumen, dataset menolak cabang
     * tanpa NPWP lebih dulu.
     *
     * @var array<string, string>
     */
    private const VALUE_FORMATS = [
        'TIN' => '/\A(\d{16})?\z/',
        'TaxInvoiceDate' => self::DATE,
        'TaxInvoiceOpt' => '/\ANormal\z/',
        'TrxCode' => '/\A(0[1-9]|10)\z/',
        'SellerIDTKU' => self::IDTKU,
        'BuyerTin' => self::TIN,
        'BuyerDocument' => '/\A(TIN|National ID|Passport|Other ID)\z/',
        'BuyerCountry' => '/\A[A-Z]{2,3}\z/',
        'BuyerIDTKU' => '/\A(\d{22}|0{6})\z/',
        'Opt' => self::GOODS_OR_SERVICE,
        'Code' => '/\A(\d{6})?\z/',
        'Name' => self::FILLED,
        'Unit' => '/\AUM\.\d{4}\z/',
        'Price' => self::AMOUNT,
        'Qty' => self::AMOUNT,
        'TotalDiscount' => self::AMOUNT,
        'TaxBase' => self::AMOUNT,
        'OtherTaxBase' => self::AMOUNT,
        'VATRate' => self::AMOUNT,
        'VAT' => self::AMOUNT,
        'STLGRate' => self::AMOUNT,
        'STLG' => self::AMOUNT,
        'TaxPeriodMonth' => self::MONTH,
        'TaxPeriodYear' => '/\A\d{4}\z/',
        'CounterpartOpt' => '/\A(Resident|Foreign)\z/',
        'CounterpartTin' => self::TIN,
        'StatusTaxExemption' => self::TAX_EXEMPTION_STATUS,
        'Position' => self::FILLED,
        'IDPlaceOfBusinessActivityOfIncomeRecipient' => self::IDTKU,
        'TaxCertificate' => self::FILLED,
        'TaxObjectCode' => '/\A\d{2}-\d{3}-\d{2}\z/',
        'Gross' => self::AMOUNT,
        'Rate' => '/\A\d+(\.\d{1,4})?\z/',
        'Document' => self::FILLED,
        'DocumentNumber' => self::FILLED,
        'DocumentDate' => self::DATE,
        'IDPlaceOfBusinessActivity' => self::IDTKU,
        'GovTreasurerOpt' => self::FILLED,
        'WithholdingDate' => self::DATE,
        'WorkForSecondEmployer' => self::YES_NO,
        'TaxPeriodMonthStart' => self::MONTH,
        'TaxPeriodMonthEnd' => self::MONTH,
        'TaxExemptOpt' => self::TAX_EXEMPTION_STATUS,
        'StatusOfWithholding' => '/\A(FullYear|PartialYear|Annualized)\z/',
        'CounterpartPosition' => self::FILLED,
        'NumberOfMonths' => '/\A(\d|1[0-2])\z/',
        'SalaryPensionJhtTht' => self::AMOUNT,
        'GrossUpOpt' => self::YES_NO,
        'IncomeTaxBenefit' => self::AMOUNT,
        'OtherBenefit' => self::AMOUNT,
        'Honorarium' => self::AMOUNT,
        'InsurancePaidByEmployer' => self::AMOUNT,
        'Natura' => self::AMOUNT,
        'TantiemBonusThr' => self::AMOUNT,
        'PensionContributionJhtThtFee' => self::AMOUNT,
        'Zakat' => self::AMOUNT,
        'Article21IncomeTax' => self::AMOUNT,
        'InvoiceNumber' => '/\A\d{17}\z/',
        'SellerTIN' => self::TIN,
        'ReturnDate' => '/\A\d{2}-\d{2}-\d{4}\z/',
        'Type' => self::GOODS_OR_SERVICE,
        'Quantity' => self::AMOUNT,
        'UnitPrice' => self::AMOUNT,
        'ReturnQuantity' => self::AMOUNT,
        'ReturnDiscount' => self::AMOUNT,
        'ReturnTaxBase' => self::AMOUNT,
        'ReturnOtherTaxBase' => self::AMOUNT,
        'ReturnOtherTaxBaseCheck' => '/\A(true|false)\z/',
        'ReturnVAT' => self::AMOUNT,
        'ReturnSTLG' => self::AMOUNT,
        'ReturnTaxBaseTotal' => self::AMOUNT,
        'ReturnOtherTaxBaseTotal' => self::AMOUNT,
        'ReturnVATTotal' => self::AMOUNT,
        'ReturnSTLGTotal' => self::AMOUNT,
        'RetailInvoice/TrxCode' => '/\A(Normal|07|08|NoVAT)\z/',
        'RetailInvoice/BuyerName' => self::FILLED,
        // Contoh XML dan petunjuk DJP menulis NPWP, sedangkan daftar referensi templat Excel-nya menulis TIN.
        'BuyerIdOpt' => '/\A(NPWP|TIN|NIK)\z/',
        'BuyerIdNumber' => self::TIN,
        'GoodServiceOpt' => self::GOODS_OR_SERVICE,
        'SerialNo' => self::FILLED,
        'TransactionDate' => self::DATE,
        'TaxBaseSellingPrice' => self::AMOUNT,
        'OtherTaxBaseSellingPrice' => self::AMOUNT,
    ];

    /**
     * @return list<array{line: int, code: int, message: string}> kosong bila sesuai
     */
    public function compare(DOMElement $document, DOMElement $sample): array
    {
        if (! $this->isSameElement($document, $sample)) {
            return [$this->error($document, "Root element must be '{$sample->nodeName}' without a namespace, as in the official DJP sample.")];
        }

        return $this->compareContent($document, $sample, $sample->nodeName, 0);
    }

    /**
     * @return list<array{line: int, code: int, message: string}>
     */
    private function compareContent(DOMElement $element, DOMElement $sample, string $path, int $depth): array
    {
        $expected = $this->childElements($sample);
        $children = $this->childElements($element);

        if ($expected === [] && $children === []) {
            return $this->checkValue($element, $sample, $path);
        }

        $repeated = str_starts_with($sample->nodeName, self::LIST_PREFIX)
            ? $expected[0]->nodeName
            : self::REPEATED_CHILDREN[$sample->nodeName] ?? null;

        if ($repeated !== null) {
            $single = array_values(array_filter($expected, fn (DOMElement $child): bool => $child->nodeName !== $repeated));
            // Daftar dokumen (anak akar) boleh kosong pada simulasi; daftar di dalam dokumen minimal satu isi.
            $minimum = $depth === 1 ? 0 : 1;
            $expected = [
                ...array_fill(0, max($minimum, count($children) - count($single)), $expected[0]),
                ...$single,
            ];
        }

        for ($index = 0; $index < max(count($expected), count($children)); $index++) {
            $want = $expected[$index] ?? null;
            $got = $children[$index] ?? null;

            if ($want === null || $got === null || ! $this->isSameElement($got, $want)) {
                return [$this->error($got ?? $element, sprintf(
                    '%s: expected %s at position %d, found %s.',
                    $path,
                    $want === null ? 'no more elements' : "'{$want->nodeName}'",
                    $index + 1,
                    $got === null ? 'nothing' : "'{$got->nodeName}'",
                ))];
            }
        }

        $errors = [];

        foreach ($children as $index => $child) {
            $childPath = $path . '/' . $child->nodeName . ($child->nodeName === $repeated ? '[' . ($index + 1) . ']' : '');
            array_push($errors, ...$this->compareContent($child, $expected[$index], $childPath, $depth + 1));
        }

        return $errors;
    }

    /**
     * @return list<array{line: int, code: int, message: string}>
     */
    private function checkValue(DOMElement $element, DOMElement $sample, string $path): array
    {
        // Contoh resmi menulis isian opsional yang kosong sebagai `xsi:nil="true"`, bukan `<Tag/>` biasa.
        $mustBeNil = $this->isNil($sample) && $element->textContent === '';

        if ($this->isNil($element) !== $mustBeNil) {
            return [$this->error($element, "{$path}: xsi:nil does not match the official DJP sample.")];
        }

        $format = self::VALUE_FORMATS[$element->parentNode?->nodeName . '/' . $element->nodeName]
            ?? self::VALUE_FORMATS[$element->nodeName]
            ?? null;

        if ($format === null || preg_match($format, $element->textContent) === 1) {
            return [];
        }

        return [$this->error($element, "{$path}: value '[REDACTED]' does not match the DJP template format.")];
    }

    private function isNil(DOMElement $element): bool
    {
        return $element->getAttributeNS(self::XSI_NAMESPACE, 'nil') === 'true';
    }

    private function isSameElement(DOMElement $element, DOMElement $sample): bool
    {
        return $element->nodeName === $sample->nodeName
            && (string) $element->namespaceURI === (string) $sample->namespaceURI;
    }

    /**
     * @return list<DOMElement>
     */
    private function childElements(DOMElement $element): array
    {
        $children = [];

        for ($child = $element->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            $children[] = $child;
        }

        return $children;
    }

    /**
     * @return array{line: int, code: int, message: string}
     */
    private function error(DOMElement $element, string $message): array
    {
        return [
            'line' => $element->getLineNo(),
            'code' => LIBXML_ERR_ERROR,
            'message' => $message,
        ];
    }
}
