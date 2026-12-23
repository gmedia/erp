<?php

namespace App\Services\Tax;

use DOMElement;

/**
 * Pembanding struktur XML Coretax dengan berkas contoh resmi DJP (#1948).
 *
 * Contoh resmi adalah satu-satunya acuan: nama, urutan, dan tingkatan elemen harus sama persis, tanpa
 * skema buatan sendiri yang dapat menyimpang dari DJP. Isi elemen diperiksa terhadap format kolom
 * templat DJP (sheet Keterangan Faktur PK). Pesan tidak pernah memuat nilai (NPWP/NIK/NITKU).
 */
final class CoretaxOfficialSampleComparator
{
    /** Anak elemen berawalan ini berulang, mis. `ListOfTaxInvoice` berisi banyak `TaxInvoice`. */
    private const LIST_PREFIX = 'ListOf';

    private const AMOUNT = '/\A\d+(\.\d{1,2})?\z/';

    /**
     * Elemen tanpa entri boleh berisi teks apa pun. `TIN` kosong hanya terjadi pada simulasi tanpa
     * faktur; begitu ada faktur, dataset menolak cabang tanpa NPWP lebih dulu.
     *
     * @var array<string, string>
     */
    private const VALUE_FORMATS = [
        'TIN' => '/\A(\d{16})?\z/',
        'TaxInvoiceDate' => '/\A\d{4}-\d{2}-\d{2}\z/',
        'TaxInvoiceOpt' => '/\ANormal\z/',
        'TrxCode' => '/\A(0[1-9]|10)\z/',
        'SellerIDTKU' => '/\A\d{22}\z/',
        'BuyerTin' => '/\A\d{16}\z/',
        'BuyerDocument' => '/\A(TIN|National ID|Passport|Other ID)\z/',
        'BuyerCountry' => '/\A[A-Z]{2,3}\z/',
        'BuyerIDTKU' => '/\A(\d{22}|0{6})\z/',
        'Opt' => '/\A[AB]\z/',
        'Code' => '/\A(\d{6})?\z/',
        'Name' => '/\S/',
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
            return $this->checkValue($element, $path);
        }

        $isList = str_starts_with($sample->nodeName, self::LIST_PREFIX);

        if ($isList) {
            // Daftar dokumen (anak akar) boleh kosong pada simulasi; daftar di dalam dokumen minimal satu isi.
            $minimum = $depth === 1 ? 0 : 1;
            $expected = array_fill(0, max($minimum, count($children)), $expected[0]);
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
            $childPath = $path . '/' . $child->nodeName . ($isList ? '[' . ($index + 1) . ']' : '');
            array_push($errors, ...$this->compareContent($child, $expected[$index], $childPath, $depth + 1));
        }

        return $errors;
    }

    /**
     * @return list<array{line: int, code: int, message: string}>
     */
    private function checkValue(DOMElement $element, string $path): array
    {
        $format = self::VALUE_FORMATS[$element->nodeName] ?? null;

        if ($format === null || preg_match($format, $element->textContent) === 1) {
            return [];
        }

        return [$this->error($element, "{$path}: value '[REDACTED]' does not match the DJP template format.")];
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
