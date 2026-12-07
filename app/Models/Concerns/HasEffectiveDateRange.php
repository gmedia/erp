<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Filter tarif bertanggal efektif (T3A-PR4, #1037).
 *
 * Baris berlaku pada tanggal D bila aktif, `effective_from <= D`, dan
 * (`effective_to` kosong atau `effective_to >= D`). Dipakai oleh tabel tarif PPh 21 dan BPJS
 * agar semua kalkulator membaca konfigurasi dengan aturan yang sama.
 *
 * @mixin Builder
 */
trait HasEffectiveDateRange
{
    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeEffectiveOn(Builder $query, string $asOfDate): Builder
    {
        return $query
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $asOfDate)
            ->where(function (Builder $inner) use ($asOfDate): void {
                $inner->whereNull('effective_to')->orWhereDate('effective_to', '>=', $asOfDate);
            });
    }
}
