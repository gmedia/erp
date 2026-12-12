<?php

namespace App\Actions\Concerns;

use App\Models\FiscalYear;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Resolusi tahun fiskal terbuka untuk tanggal dokumen pada action draft
 * (surat jalan, retur penjualan).
 */
trait ResolvesOpenFiscalYear
{
    /**
     * @param  string  $attribute  atribut yang dilaporkan pada ValidationException
     * @param  string  $messageKey  kunci terjemahan pesan kesalahan
     */
    protected function fiscalYearIdFor(Carbon $date, string $attribute, string $messageKey): int
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->first();

        if ($fiscalYear === null || ! $fiscalYear->isOpen()) {
            throw ValidationException::withMessages([
                $attribute => [__($messageKey)],
            ])->status(422);
        }

        return (int) $fiscalYear->id;
    }
}
