<?php

namespace App\Actions\Concerns;

use Illuminate\Database\Query\Builder;

/**
 * Mode mata uang laporan (aditif, non-breaking).
 *
 * - `original` (default): perilaku lama. Dokumen harus satu mata uang (CurrencyGuard).
 * - `base`: total dinyatakan dalam IDR. Guard dilewati; nilai dokumen valas dikali
 *   kurs dokumen (`exchange_rate`), sehingga dokumen IDR + USD dapat diagregasi.
 */
trait ResolvesReportCurrencyMode
{
    public const CURRENCY_MODE_ORIGINAL = 'original';

    public const CURRENCY_MODE_BASE = 'base';

    /**
     * @return 'original'|'base'
     */
    protected function resolveCurrencyMode(mixed $value): string
    {
        return $value === self::CURRENCY_MODE_BASE
            ? self::CURRENCY_MODE_BASE
            : self::CURRENCY_MODE_ORIGINAL;
    }

    protected function isBaseCurrencyMode(string $currencyMode): bool
    {
        return $currencyMode === self::CURRENCY_MODE_BASE;
    }

    /**
     * Versi aman untuk filter mata uang: bila mode base, guard tidak dijalankan.
     */
    protected function assertSingleCurrencyUnlessBase(
        string $currencyMode,
        Builder $query,
        string $context,
        string $column = 'currency',
    ): void {
        if ($this->isBaseCurrencyMode($currencyMode)) {
            return;
        }

        $this->assertSingleCurrency($query, $context, $column);
    }
}
