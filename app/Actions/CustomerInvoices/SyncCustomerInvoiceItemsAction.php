<?php

namespace App\Actions\CustomerInvoices;

use App\Actions\Concerns\CalculatesTransactionLineTotals;
use App\Actions\Concerns\RecreatesItems;
use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Models\CustomerInvoice;

class SyncCustomerInvoiceItemsAction
{
    use CalculatesTransactionLineTotals;
    use RecreatesItems;
    use SnapshotsDocumentFx;

    public function __construct(
        private readonly SyncCustomerInvoiceTaxLinesAction $syncTaxLines,
    ) {}

    public function execute(CustomerInvoice $customerInvoice, array $items): void
    {
        if ($customerInvoice->journal_entry_id !== null && $customerInvoice->status !== 'draft') {
            $this->updatePostedLines($customerInvoice, $items);

            return;
        }

        $normalized = $this->recreateItems($customerInvoice->items(), $items, function (array $item): array {
            $quantity = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];
            $discountPercent = (float) ($item['discount_percent'] ?? 0);
            $taxPercent = (float) ($item['tax_percent'] ?? 0);

            $lineTotal = $this->calculateLineTotal($quantity, $unitPrice, $discountPercent, $taxPercent);

            return [
                'product_id' => $item['product_id'] ?? null,
                'account_id' => (int) $item['account_id'],
                'description' => $item['description'],
                'quantity' => $quantity,
                'unit_id' => $item['unit_id'] ?? null,
                'unit_price' => $unitPrice,
                'discount_percent' => $discountPercent,
                'tax_percent' => $taxPercent,
                'line_total' => $lineTotal,
                'notes' => $item['notes'] ?? null,
            ];
        });

        $subtotal = $this->calculateSubtotal($normalized);
        $discountAmount = $this->calculateDiscountAmount($normalized);
        $taxAmount = $this->calculateTaxAmount($normalized);
        $grandTotal = $this->calculateGrandTotal($normalized);

        $amountReceived = (float) $customerInvoice->amount_received;
        $creditNoteAmount = (float) $customerInvoice->credit_note_amount;
        $amountDue = $grandTotal - $amountReceived - $creditNoteAmount;

        $customerInvoice->update([
            'subtotal' => (string) $subtotal,
            'discount_amount' => (string) $discountAmount,
            'tax_amount' => (string) $taxAmount,
            'grand_total' => (string) $grandTotal,
            'amount_due' => (string) $amountDue,
            ...$this->fxSnapshot($customerInvoice, $subtotal, $taxAmount, $grandTotal),
        ]);

        // Baris pajak masih menunjuk baris yang baru saja dihapus (#1993).
        $this->syncTaxLines->execute($customerInvoice);
    }

    /**
     * Draft PUT tanpa items: kurs & base_* dihitung ulang dari total tersimpan (B4).
     *
     * @param  array<string, mixed>  $changes
     */
    public function refreshHeaderFx(CustomerInvoice $customerInvoice, array $changes, bool $currencyChanged): void
    {
        $this->refreshInvoiceLikeFx($customerInvoice, $changes, 'invoice_date', $currencyChanged);
    }

    /**
     * Faktur yang sudah dijurnal: nilai, akun, dan jumlah baris sudah dikunci LocksPostedDocumentValues, jadi hanya
     * teks baris yang bisa berubah. Baris tidak dibuat ulang agar tautan pajak, pesanan, dan returnya tetap utuh.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function updatePostedLines(CustomerInvoice $customerInvoice, array $items): void
    {
        $rows = array_values($items);

        foreach ($customerInvoice->items()->orderBy('id')->get() as $index => $line) {
            if (isset($rows[$index])) {
                $line->update([
                    'description' => $rows[$index]['description'],
                    'notes' => $rows[$index]['notes'] ?? null,
                ]);
            }
        }

        $customerInvoice->update(['amount_due' => $customerInvoice->outstandingAmountDue()]);
    }
}
