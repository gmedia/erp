<?php

namespace App\Services\Currency;

/**
 * Kalkulator selisih kurs terealisasi untuk pelunasan valas (T2A-PR4, #1020).
 *
 * Stateless dan aman untuk Octane. Seluruh aritmetika memakai bcmath dengan pembulatan half-up
 * ke 2 desimal lewat DocumentFxCalculator::toBaseAmount.
 *
 * Konvensi: `realized` bertanda positif = laba kurs (Cr), negatif = rugi kurs (Dr). Arah untuk
 * AR dan AP dibedakan oleh pemanggil lewat `settledMinusDocBase()` / `docBaseMinusSettled()`.
 */
class RealizedFxSettlementCalculator
{
    public function __construct(
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * Nilai base IDR bagian dokumen yang diselesaikan, pada kurs historis dokumen.
     */
    public function docBasePortion(string $allocationForeign, string $docRate): string
    {
        return $this->fx->toBaseAmount($allocationForeign, $docRate);
    }

    /**
     * Realized FX untuk AR (penerimaan): penyelesaian base IDR dikurangi bagian dokumen base IDR.
     * Positif = laba kurs, negatif = rugi kurs.
     */
    public function arRealized(string $settledBase, string $docBasePortion): string
    {
        return bcsub($settledBase, $docBasePortion, 2);
    }

    /**
     * Realized FX untuk AP (pembayaran): bagian dokumen base IDR dikurangi penyelesaian base IDR.
     * Positif = laba kurs, negatif = rugi kurs.
     */
    public function apRealized(string $settledBase, string $docBasePortion): string
    {
        return bcsub($docBasePortion, $settledBase, 2);
    }

    /**
     * Selisih harga base IDR (AP bill vs GR): nilai bill base IDR dikurangi nilai GR base IDR.
     */
    public function priceVarianceBase(string $billBase, string $grBase): string
    {
        return bcsub($billBase, $grBase, 2);
    }
}
