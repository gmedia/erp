<?php

namespace App\Actions\AccountingPosting\Concerns;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Services\Currency\DocumentFxCalculator;
use App\Services\Currency\RealizedFxSettlementCalculator;

/**
 * Selisih kurs terealisasi pelunasan valas (T2A-PR4, #1020), dipakai bersama AR Receipt & AP Payment.
 *
 * Jalur IDR TIDAK memanggil helper ini (zero FX account lookup). Untuk valas:
 * - tiap alokasi diselesaikan pada kurs pembayaran, bagian dokumen pada kurs historis dokumen;
 * - selisihnya (`realized`) dijurnal ke akun laba/rugi kurs, bukan ke kas maupun AR/AP;
 * - kas, diskon, dan potong PPh dikonversi ke base IDR dengan kurs pembayaran.
 *
 * Konvensi selisih: `realized` bertanda positif = laba kurs (Cr), negatif = rugi kurs (Dr).
 */
trait PostsRealizedFxSettlement
{
    /**
     * Hasil konversi satu alokasi valas.
     *
     * @return array{settled_base: string, doc_base: string, realized: string}
     */
    protected function realizedFxForAllocation(
        string $settledForeign,
        string $docRate,
        string $paymentRate,
        bool $isAr,
    ): array {
        $calc = app(RealizedFxSettlementCalculator::class);
        $fx = app(DocumentFxCalculator::class);

        $settledBase = $fx->toBaseAmount($settledForeign, $paymentRate);
        $docBase = $calc->docBasePortion($settledForeign, $docRate);

        return [
            'settled_base' => $settledBase,
            'doc_base' => $docBase,
            'realized' => $isAr
                ? $calc->arRealized($settledBase, $docBase)
                : $calc->apRealized($settledBase, $docBase),
        ];
    }

    /**
     * Baris jurnal selisih kurs: laba = kredit (akun gain), rugi = debit (akun loss).
     * Akun di-resolve fail-closed (422 fx.gl_account_not_configured). Nilai nol -> null.
     *
     * @return array{account_id: int, debit: float, credit: float, memo: string}|null
     */
    protected function realizedFxLine(
        string $realized,
        ResolveControlAccountAction $resolver,
        string $entryDate,
        string $memo,
    ): ?array {
        if (bccomp($realized, '0', 2) === 0) {
            return null;
        }

        $isGain = bccomp($realized, '0', 2) > 0;
        $settingKey = $isGain ? 'fx_realized_gain_account_id' : 'fx_realized_loss_account_id';
        $amount = (float) ltrim($realized, '-');

        return [
            'account_id' => $resolver->resolveFxAccount($settingKey, $entryDate)->id,
            'debit' => $isGain ? 0.0 : $amount,
            'credit' => $isGain ? $amount : 0.0,
            'memo' => $memo,
        ];
    }
}
