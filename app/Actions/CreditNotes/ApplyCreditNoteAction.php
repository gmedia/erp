<?php

namespace App\Actions\CreditNotes;

use App\Actions\AccountingPosting\PostCreditNoteJournalAction;
use App\Actions\SalesOrders\RefreshSalesOrderBilledStatusAction;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ApplyCreditNoteAction
{
    public function __construct(
        private PostCreditNoteJournalAction $postJournal,
        private SyncCreditNoteTaxLinesAction $syncTaxLines,
        private RefreshSalesOrderBilledStatusAction $refreshBilledStatus,
    ) {}

    public function execute(CreditNote $creditNote): CreditNote
    {
        if ($creditNote->status !== 'confirmed') {
            throw new InvalidArgumentException('Only confirmed credit notes can be applied.');
        }

        if ($creditNote->customerInvoice === null) {
            throw new InvalidArgumentException('Credit note must be linked to an invoice.');
        }

        // DB::transaction terluar mematikan coba ulang: $creditNote dimuat di luar transaksi, jadi percobaan kedua akan
        // menganggap status `applied` sudah tersimpan.
        return DB::transaction(fn () => $this->refreshBilledStatus->execute($creditNote->salesReturn?->sales_order_id, function () use ($creditNote) {
            // Sebelum cek sisa tagihan: perbaikan baris pajak bisa mengubah grand_total (#1997).
            $this->syncTaxLines->repairOrphans($creditNote);

            // Dibaca terkunci: penerimaan atau uang muka lain bisa mengubah sisanya sejak nota kredit dimuat (#2097).
            $invoice = CustomerInvoice::query()->whereKey($creditNote->customer_invoice_id)->lockForUpdate()->firstOrFail();

            if ((float) $creditNote->grand_total > (float) $invoice->amount_due) {
                throw new InvalidArgumentException('Credit note amount exceeds invoice outstanding.');
            }

            $creditNote->update(['status' => 'applied']);

            $this->postJournal->execute($creditNote);

            $invoice->updateBalance([
                'credit_note_amount' => bcadd((string) $invoice->credit_note_amount, (string) $creditNote->grand_total, 2),
            ]);

            return $creditNote->fresh();
        }));
    }
}
