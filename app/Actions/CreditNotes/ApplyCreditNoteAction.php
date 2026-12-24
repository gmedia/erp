<?php

namespace App\Actions\CreditNotes;

use App\Actions\AccountingPosting\PostCreditNoteJournalAction;
use App\Actions\SalesOrders\RefreshSalesOrderBilledStatusAction;
use App\Models\CreditNote;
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

        $invoice = $creditNote->customerInvoice;
        if (! $invoice) {
            throw new InvalidArgumentException('Credit note must be linked to an invoice.');
        }

        // DB::transaction terluar mematikan coba ulang: $creditNote dimuat di luar transaksi, jadi percobaan kedua akan
        // menganggap status `applied` sudah tersimpan.
        return DB::transaction(fn () => $this->refreshBilledStatus->execute($creditNote->salesReturn?->sales_order_id, function () use ($creditNote, $invoice) {
            // Sebelum cek sisa tagihan: perbaikan baris pajak bisa mengubah grand_total (#1997).
            $this->syncTaxLines->repairOrphans($creditNote);

            if ((float) $creditNote->grand_total > (float) $invoice->amount_due) {
                throw new InvalidArgumentException('Credit note amount exceeds invoice outstanding.');
            }

            $creditNote->update(['status' => 'applied']);

            $this->postJournal->execute($creditNote);

            $newCreditNoteAmount = (float) $invoice->credit_note_amount + (float) $creditNote->grand_total;
            $amountDue = (float) $invoice->grand_total
                - (float) $invoice->amount_received
                - $newCreditNoteAmount
                - (float) $invoice->withholding_tax_amount;
            $invoice->update([
                'credit_note_amount' => (string) $newCreditNoteAmount,
                'amount_due' => (string) $amountDue,
            ]);
            $invoice->updatePaymentStatus();

            return $creditNote->fresh();
        }));
    }
}
