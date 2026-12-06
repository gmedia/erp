<?php

namespace App\Services\Currency;

use App\Models\Currency;

/**
 * Snapshot kurs komersial (PSAK 10) untuk dokumen valas saat simpan (T2A-PR4, #1020).
 *
 * Satu sumber untuk CustomerInvoice, SupplierBill, CreditNote, ArReceipt, dan ApPayment:
 * - IDR: kurs 1.000000 dan base_* = nominal IDR persis; tidak menyentuh tabel exchange_rates.
 * - Valas: kurs komersial lewat DocumentFxCalculator::resolveCommercialRate (tidak pernah tax_kmk).
 *
 * Stateless dan aman untuk Octane.
 */
class DocumentFxSnapshotService
{
    public function __construct(
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * Mata uang IDR tidak memerlukan lookup kurs: dipakai untuk melewati jalur valas sepenuhnya.
     */
    public static function isBase(?string $currency): bool
    {
        return strtoupper(trim((string) ($currency ?? Currency::BASE_IDR))) === Currency::BASE_IDR;
    }

    /**
     * Kurs dokumen untuk header dokumen (exchange_rate saja).
     */
    public function resolveRate(
        string $currency,
        string $documentDate,
        ?int $branchId,
        ?int $companyId,
        ?string $explicitRate,
    ): string {
        return $this->fx->resolveCommercialRate($currency, $documentDate, $branchId, $companyId, $explicitRate);
    }

    /**
     * Snapshot header invoice-like: subtotal, pajak, grand total dalam base IDR.
     *
     * @return array{exchange_rate: string, base_subtotal: string, base_tax_amount: string, base_grand_total: string}
     */
    public function invoiceTotals(
        string $currency,
        string $documentDate,
        ?int $branchId,
        ?int $companyId,
        ?string $explicitRate,
        string $subtotal,
        string $taxAmount,
        string $grandTotal,
    ): array {
        $rate = $this->resolveRate($currency, $documentDate, $branchId, $companyId, $explicitRate);

        return $this->fx->computeTotals($currency, $rate, $subtotal, $taxAmount, $grandTotal);
    }

    /**
     * Snapshot header pembayaran (AR Receipt / AP Payment): exchange_rate dan base_amount.
     *
     * @return array{exchange_rate: string, base_amount: string}
     */
    public function paymentTotals(
        string $currency,
        string $documentDate,
        ?int $branchId,
        ?int $companyId,
        ?string $explicitRate,
        string $amount,
    ): array {
        $rate = $this->resolveRate($currency, $documentDate, $branchId, $companyId, $explicitRate);

        return [
            'exchange_rate' => $rate,
            'base_amount' => $this->fx->toBaseAmount($amount, $rate),
        ];
    }
}
