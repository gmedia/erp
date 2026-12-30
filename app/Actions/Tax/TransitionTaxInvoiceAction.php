<?php

namespace App\Actions\Tax;

use App\Actions\AccountingPosting\PostPurchaseNotaReturJournalAction;
use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\TaxInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transisi status Faktur Pajak: draft -> ready_to_export, serta pembatalan.
 *
 * Faktur yang sudah reported/replaced/cancelled tidak boleh dibatalkan (retensi UU KUP).
 * Setiap perubahan tetap menegakkan penguncian periode pada tax_date.
 */
class TransitionTaxInvoiceAction
{
    use InteractsWithTaxInvoicePeriod;

    public function __construct(
        private readonly PostPurchaseNotaReturJournalAction $purchaseNotaReturJournal,
    ) {}

    public function markReady(TaxInvoice $taxInvoice): TaxInvoice
    {
        return DB::transaction(function () use ($taxInvoice): TaxInvoice {
            $locked = $this->lockOrFail($taxInvoice);

            if ($locked->status !== TaxInvoice::STATUS_DRAFT) {
                throw $this->invalidTransition($locked);
            }

            $this->assertTaxInvoicePeriodOpen($locked);

            $locked->forceFill(['status' => TaxInvoice::STATUS_READY_TO_EXPORT])->save();

            return $locked->refresh();
        });
    }

    public function cancel(TaxInvoice $taxInvoice): TaxInvoice
    {
        return DB::transaction(function () use ($taxInvoice): TaxInvoice {
            $locked = $this->lockOrFail($taxInvoice);

            if (in_array($locked->status, [TaxInvoice::STATUS_REPORTED, TaxInvoice::STATUS_REPLACED, TaxInvoice::STATUS_CANCELLED], true)) {
                throw $this->invalidTransition($locked);
            }

            $this->assertTaxInvoicePeriodOpen($locked);

            $locked->forceFill(['status' => TaxInvoice::STATUS_CANCELLED])->save();
            $this->purchaseNotaReturJournal->reverse($locked);

            return $locked->refresh();
        });
    }

    private function lockOrFail(TaxInvoice $taxInvoice): TaxInvoice
    {
        return TaxInvoice::query()->whereKey($taxInvoice->getKey())->lockForUpdate()->firstOrFail();
    }

    private function invalidTransition(TaxInvoice $taxInvoice): ValidationException
    {
        return ValidationException::withMessages([
            'status' => __('tax_invoices.invalid_status_transition', ['status' => $taxInvoice->status]),
        ]);
    }
}
