<?php

namespace App\Actions\CreditNotes;

use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\Currency;
use App\Models\TaxDocumentLine;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\ValidationException;

/**
 * Menghitung ulang `tax_document_lines` nota kredit yang belum dijurnal setelah barisnya dibuat ulang (#1997).
 *
 * Baris pajak menunjuk id baris nota kredit. Bila id itu sudah tidak ada, jurnal memakai `line_total` (termasuk PPN)
 * sebagai nilai retur lalu menambahkan PPN sekali lagi. Nota kredit tidak menyimpan grup pajaknya, jadi grup dan kurs
 * pajak diambil dari baris pajak yang ada, atau dari retur penjualan asalnya bila PPN sempat dihapus dari semua baris.
 * Nota kredit tanpa keduanya (mode legacy) tidak disentuh.
 *
 * Tidak membuka transaksi: pemanggil wajib membungkusnya bersama pembuatan ulang baris atau posting jurnal.
 */
class SyncCreditNoteTaxLinesAction
{
    use SnapshotsDocumentFx;

    public function __construct(
        private readonly SyncDocumentTaxLinesAction $syncDocumentTaxLines,
    ) {}

    /**
     * @throws ValidationException 422 bila baris kena pajak tidak punya aturan PPN yang berlaku pada tanggal nota kredit
     */
    public function execute(CreditNote $creditNote): void
    {
        /** @var TaxDocumentLine|null $previous */
        $previous = $creditNote->taxDocumentLines()->with('taxRule')->orderBy('id')->first();

        $taxGroupId = $previous !== null
            ? $previous->taxRule->tax_group_id
            : $creditNote->salesReturn?->items()->whereNotNull('tax_group_id')->orderBy('id')->value('tax_group_id');

        if ($taxGroupId === null) {
            return;
        }

        $taxLines = $this->syncDocumentTaxLines->execute(
            $creditNote,
            (int) $taxGroupId,
            $creditNote->credit_note_date->toDateString(),
            $previous->tax_exchange_rate ?? 1,
        );

        $this->reconcileLineTotals($creditNote, $taxLines);
        $this->reconcileHeader($creditNote);
    }

    /**
     * Nota kredit yang disunting sebelum #1997 masih membawa baris pajak yatim; perbaiki sebelum dijurnal.
     */
    public function repairOrphans(CreditNote $creditNote): void
    {
        $hasOrphans = $creditNote->taxDocumentLines()
            ->where('taxable_item_type', (new CreditNoteItem)->getMorphClass())
            ->whereNotIn('taxable_item_id', $creditNote->items()->select('id'))
            ->exists();

        if ($hasOrphans) {
            $this->execute($creditNote);
        }
    }

    /**
     * `line_total` = nilai bersih + PPN dari baris pajaknya. Tarif nominal baris bisa berbeda dari pajak sebenarnya
     * (DPP nilai lain, harga termasuk PPN).
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     */
    private function reconcileLineTotals(CreditNote $creditNote, EloquentCollection $taxLines): void
    {
        $vatLines = $taxLines->where('is_withholding', false)->groupBy('taxable_item_id');

        foreach ($creditNote->items()->where('tax_percent', '>', 0)->get() as $item) {
            $itemVatLines = $vatLines->get($item->getKey());

            if ($itemVatLines === null) {
                throw ValidationException::withMessages([
                    'items' => [__('credit_notes.tax_rule_not_effective', [
                        'date' => $creditNote->credit_note_date->toDateString(),
                    ])],
                ]);
            }

            $item->update([
                'line_total' => $itemVatLines->reduce(
                    fn (string $total, TaxDocumentLine $line): string => bcadd($total, $line->tax_amount, 2),
                    $itemVatLines->first()->base_amount,
                ),
            ]);
        }
    }

    /**
     * Header seimbang (subtotal + pajak = grand total), lalu nilai dasar mengikuti total akhir.
     */
    private function reconcileHeader(CreditNote $creditNote): void
    {
        $taxAmount = (string) $creditNote->tax_amount;
        $grandTotal = (string) $creditNote->grand_total;
        $subtotal = bcsub($grandTotal, $taxAmount, 2);

        $creditNote->update([
            'subtotal' => $subtotal,
            ...$this->fxSnapshot(
                $creditNote,
                $subtotal,
                $taxAmount,
                $grandTotal,
                'credit_note_date',
                $creditNote->customerInvoice->currency ?? Currency::BASE_IDR,
            ),
        ]);
    }
}
