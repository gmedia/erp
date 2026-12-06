<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

/**
 * Pemeriksaan mata uang alokasi (T2A-PR4, #1020): setiap dokumen yang dialokasikan harus memakai
 * mata uang yang sama dengan receipt/payment. Dipakai bersama oleh AR Receipt dan AP Payment.
 *
 * Tidak melempar exception di sini; pelanggaran menjadi error validasi dengan kunci
 * `fx.allocation_currency_mismatch` agar konsisten dengan kontrak 422 lainnya.
 */
trait ValidatesAllocationCurrencyMatch
{
    /**
     * Mata uang tersimpan dokumen dari route model (Update). Store tidak punya route model -> IDR.
     */
    protected function storedCurrency(string $routeParameter): string
    {
        $document = $this->route($routeParameter);

        return $document instanceof Model
            ? (string) ($document->getAttribute('currency') ?? 'IDR')
            : 'IDR';
    }

    /**
     * @param  iterable<int, int|string>  $documentIds  ID dokumen yang dialokasikan (per baris)
     * @param  callable(int): ?string  $currencyOf  Mengembalikan mata uang dokumen (null bila tidak ditemukan)
     */
    protected function validateAllocationCurrencies(
        Validator $validator,
        string $headerCurrency,
        iterable $documentIds,
        callable $currencyOf,
        string $attributePrefix,
    ): void {
        $expected = strtoupper(trim($headerCurrency));

        foreach ($documentIds as $index => $documentId) {
            $currency = $currencyOf((int) $documentId);

            if ($currency !== null && strtoupper($currency) !== $expected) {
                $validator->errors()->add(
                    "{$attributePrefix}.{$index}",
                    __('fx.allocation_currency_mismatch'),
                );
            }
        }
    }
}
