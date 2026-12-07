<?php

namespace App\Actions\AccountingPosting\Concerns;

use App\Models\Currency;
use App\Services\Currency\DocumentFxCalculator;

/**
 * Konversi baris jurnal dokumen valas ke base IDR (T2A-PR4, #1020).
 *
 * Jalur IDR murni TIDAK memanggil helper ini: pemanggil melewati konversi bila mata uang = IDR,
 * sehingga perilaku IDR tetap identik. Kurs wajib lolos validatedRateOrFail (> 0, plain decimal).
 *
 * Mata uang fungsional perusahaan (T4D-PR3a, #1082): bila `$functionalCurrency` diberikan dan sama
 * dengan mata uang dokumen, dokumen sudah dalam mata uang fungsional dan TIDAK dikonversi lagi
 * (mencegah konversi ganda pada entitas anak USD/SGD). `null` = IDR (tanpa perubahan).
 */
trait ConvertsJournalLinesToBaseCurrency
{
    /**
     * Mata uang dokumen valas (bukan IDR). Dokumen tanpa mata uang dianggap IDR.
     */
    protected function isForeignCurrency(?string $currency, ?string $functionalCurrency = null): bool
    {
        $functional = strtoupper(trim((string) ($functionalCurrency ?? ''))) ?: Currency::BASE_IDR;

        return strtoupper(trim((string) ($currency ?? $functional))) !== $functional;
    }

    /**
     * Closure konversi base IDR untuk dokumen valas; null untuk IDR (jalur tidak berubah).
     * Kurs divalidasi sekali di sini (fail-closed 422 fx.rate_invalid bila <= 0 / tidak valid).
     */
    protected function baseConverterFor(?string $currency, string $documentRate, string $date, ?string $functionalCurrency = null): ?callable
    {
        if (! $this->isForeignCurrency($currency, $functionalCurrency)) {
            return null;
        }

        $code = strtoupper(trim((string) $currency));
        $rate = DocumentFxCalculator::validatedRateOrFail($documentRate, $code, $date);
        $fx = app(DocumentFxCalculator::class);

        return static fn (string|float|int $amount): float => (float) $fx->toBaseAmount($amount, $rate);
    }
}
