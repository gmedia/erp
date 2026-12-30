<?php

namespace App\Actions\Tax;

use App\Actions\AccountingPosting\PostPurchaseNotaReturJournalAction;
use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\TaxInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hapus Faktur Pajak draft. Dijalankan dalam transaksi dengan baris terkunci agar status dan
 * periode dicek terhadap data terbaru.
 *
 * Dokumen yang sudah punya Faktur Pengganti/Nota Retur tidak boleh dihapus: relasi
 * replaced_tax_invoice_id memakai restrictOnDelete, dan rantai audit 10 tahun UU KUP harus utuh.
 */
class DeleteTaxInvoiceAction
{
    use InteractsWithTaxInvoicePeriod;

    public function __construct(
        private readonly PostPurchaseNotaReturJournalAction $purchaseNotaReturJournal,
    ) {}

    public function execute(TaxInvoice $taxInvoice): void
    {
        DB::transaction(function () use ($taxInvoice): void {
            $locked = TaxInvoice::query()->whereKey($taxInvoice->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== TaxInvoice::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => __('tax_invoices.only_draft_deletable'),
                ]);
            }

            $this->assertTaxInvoicePeriodOpen($locked);

            if ($locked->replacements()->exists()) {
                throw ValidationException::withMessages([
                    'replacements' => __('tax_invoices.has_replacements'),
                ]);
            }

            $this->purchaseNotaReturJournal->reverse($locked);
            $locked->delete();
        });
    }
}
