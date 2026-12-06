<?php

namespace App\Actions\Tax\Concerns;

use App\Actions\Concerns\RoundsLineAmounts;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Supplier;
use App\Models\TaxInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Helper bersama Faktur Pajak (T1A-PR4): penguncian periode, resolusi FiscalYear dari tax_date,
 * konversi Kurs Pajak KMK, dan snapshot identitas lawan transaksi.
 *
 * Dipakai oleh CreateTaxInvoiceAction, ReplaceTaxInvoiceAction, dan CreateNotaReturAction
 * agar logika ini tidak terduplikasi (SonarCloud duplication gate).
 */
trait InteractsWithTaxInvoicePeriod
{
    use RoundsLineAmounts;

    /**
     * Tolak 422 bila tax_date jatuh pada periode monthly/annual yang berstatus closed.
     */
    protected function assertTaxDateOpen(Carbon $taxDate): void
    {
        $fiscalYear = $this->resolveFiscalYearFor($taxDate);

        if ($fiscalYear === null) {
            throw ValidationException::withMessages([
                'tax_date' => __('tax_invoices.fiscal_year_missing', ['date' => $taxDate->toDateString()]),
            ]);
        }

        app(AssertPeriodOpenForPostingAction::class)->execute($fiscalYear->id, $taxDate->toDateString());
    }

    /**
     * FiscalYear yang rentang start_date..end_date-nya memuat tanggal pajak.
     */
    protected function resolveFiscalYearFor(Carbon $taxDate): ?FiscalYear
    {
        return FiscalYear::query()
            ->whereDate('start_date', '<=', $taxDate->toDateString())
            ->whereDate('end_date', '>=', $taxDate->toDateString())
            ->first();
    }

    /**
     * Kurs Pajak KMK dikonversi ke IDR dengan skala bcmath 8, lalu dibulatkan 2 desimal per nilai.
     * Kurs komersial PSAK 10 tidak pernah dipakai di sini.
     */
    protected function toIdr(float|int|string $amount, float|int|string $taxExchangeRate): float
    {
        $converted = bcmul((string) $amount, (string) $taxExchangeRate, 8);

        return $this->roundLineAmount($converted);
    }

    /**
     * Snapshot identitas lawan transaksi dari Customer atau Supplier.
     *
     * @return array{counterparty_name: string, counterparty_npwp_16: ?string, counterparty_nik: ?string, counterparty_nitku_22: ?string, counterparty_address: ?string}
     */
    protected function counterpartySnapshot(Customer|Supplier $party): array
    {
        return [
            'counterparty_name' => (string) $party->name,
            'counterparty_npwp_16' => $party->npwp_16,
            'counterparty_nik' => $party->nik,
            'counterparty_nitku_22' => $party->nitku_22,
            'counterparty_address' => $party->tax_address ?? $party->address,
        ];
    }

    /**
     * Nomor periode pajak (bulan & tahun) dari payload bila dikirim, selain itu diturunkan dari tax_date.
     *
     * @param  array<string, mixed>  $payload
     * @return array{tax_period_month: int, tax_period_year: int}
     */
    protected function taxPeriodFor(Carbon $taxDate, array $payload = []): array
    {
        return [
            'tax_period_month' => (int) ($payload['tax_period_month'] ?? $taxDate->month),
            'tax_period_year' => (int) ($payload['tax_period_year'] ?? $taxDate->year),
        ];
    }

    /**
     * company_id diisi dari cabang bila ada, selain itu default 1.
     */
    protected function companyIdForBranch(int $branchId): int
    {
        $companyId = Branch::query()->whereKey($branchId)->value('company_id');

        return $companyId !== null ? (int) $companyId : 1;
    }

    /**
     * Status yang boleh dijadikan dasar Faktur Pengganti atau Nota Retur.
     */
    protected function assertOriginalReplaceable(TaxInvoice $original): void
    {
        if ($original->document_kind === TaxInvoice::KIND_NOTA_RETUR) {
            throw ValidationException::withMessages([
                'tax_invoice' => __('tax_invoices.original_is_nota_retur'),
            ]);
        }

        if (in_array($original->status, [TaxInvoice::STATUS_REPLACED, TaxInvoice::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages([
                'tax_invoice' => __('tax_invoices.original_not_replaceable', ['status' => $original->status]),
            ]);
        }
    }
}
