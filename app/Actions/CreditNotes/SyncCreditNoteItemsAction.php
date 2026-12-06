<?php

namespace App\Actions\CreditNotes;

use App\Actions\Concerns\CalculatesTransactionLineTotals;
use App\Actions\Concerns\RecreatesItems;
use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Models\CreditNote;
use App\Models\Currency;
use App\Models\CustomerInvoice;

class SyncCreditNoteItemsAction
{
    use CalculatesTransactionLineTotals;
    use RecreatesItems;
    use SnapshotsDocumentFx;

    public function execute(CreditNote $creditNote, array $items): void
    {
        $normalized = $this->recreateItems($creditNote->items(), $items, function (array $item): array {
            $quantity = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];
            $taxPercent = (float) ($item['tax_percent'] ?? 0);

            $lineTotal = $this->calculateLineTotal($quantity, $unitPrice, 0, $taxPercent);

            return [
                'product_id' => $item['product_id'] ?? null,
                'account_id' => (int) $item['account_id'],
                'description' => $item['description'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'tax_percent' => $taxPercent,
                'line_total' => $lineTotal,
                'notes' => $item['notes'] ?? null,
            ];
        });

        $subtotal = $this->calculateSubtotal($normalized);
        $taxAmount = $this->calculateTaxAmount($normalized);
        $grandTotal = $this->calculateGrandTotal($normalized);

        $creditNote->update([
            'subtotal' => (string) $subtotal,
            'tax_amount' => (string) $taxAmount,
            'grand_total' => (string) $grandTotal,
            ...$this->creditNoteFxSnapshot($creditNote, $subtotal, $taxAmount, $grandTotal),
        ]);
    }

    /**
     * Draft PUT tanpa items: kurs & base_* dihitung ulang dari total tersimpan (B4).
     *
     * @param  array<string, mixed>  $changes
     */
    public function refreshHeaderFx(CreditNote $creditNote, array $changes, bool $invoiceChanged): void
    {
        // Blocker #2d: CN terposting/batal tidak boleh menyentuh base_*.
        if (! $this->shouldRefreshInvoiceLikeFx($creditNote)) {
            return;
        }

        if (! $this->prepareFxRefresh($changes, ['grand_total', 'subtotal', 'tax_amount', 'exchange_rate', 'credit_note_date'], $invoiceChanged)) {
            return;
        }

        $this->clearRateForCurrencyChange($creditNote, $changes, $invoiceChanged);

        $creditNote->update($this->creditNoteFxSnapshot(
            $creditNote,
            (string) $creditNote->getAttribute('subtotal'),
            (string) $creditNote->getAttribute('tax_amount'),
            (string) $creditNote->getAttribute('grand_total'),
        ));
    }

    /**
     * credit_notes tidak punya kolom currency: mata uang diwarisi dari invoice asal (default IDR).
     *
     * @return array{exchange_rate: string, base_subtotal: string, base_tax_amount: string, base_grand_total: string}
     */
    private function creditNoteFxSnapshot(CreditNote $creditNote, float|string $subtotal, float|string $taxAmount, float|string $grandTotal): array
    {
        $invoice = $creditNote->customerInvoice;
        $currency = $invoice instanceof CustomerInvoice ? (string) $invoice->currency : Currency::BASE_IDR;

        return $this->fxSnapshot($creditNote, $subtotal, $taxAmount, $grandTotal, 'credit_note_date', $currency);
    }
}
